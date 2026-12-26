<?php
/**
 * Extract WordPress calls without loading plugins. Focused CI has PHP but no Composer vendor tree.
 * Only literal values and a few unambiguous forms are evaluated. Everything else stays unresolved.
 */

declare(strict_types=1);

const TARGETS = [
    'get_post_meta' => ['post_meta', 1, 'key'],
    'add_post_meta' => ['post_meta', 1, 'meta_key'],
    'update_post_meta' => ['post_meta', 1, 'meta_key'],
    'delete_post_meta' => ['post_meta', 1, 'meta_key'],
    'get_option' => ['options', 0, 'option'],
    'add_option' => ['options', 0, 'option'],
    'update_option' => ['options', 0, 'option'],
    'delete_option' => ['options', 0, 'option'],
    'add_shortcode' => ['shortcodes', 0, 'tag'],
    'current_user_can' => ['capabilities', 0, 'capability'],
    'add_action' => ['ajax_actions', 0, 'hook_name'],
    'register_rest_route' => ['rest_routes', 1, 'route'],
    'wp_schedule_event' => ['cron_hooks', 2, 'hook'],
    'wp_schedule_single_event' => ['cron_hooks', 1, 'hook'],
];

function arguments(array $tokens): array
{
    $args = [];
    foreach (parts($tokens, ',') as $index => $arg) {
        if (($arg[1]->text ?? '') === ':' && $arg[0]->id === T_STRING) {
            $args[$arg[0]->text] = array_slice($arg, 2);
        } elseif ($arg) {
            $args[$index] = $arg;
        }
    }
    return $args;
}

/** Split on a top-level operator. Never split inside a nested call, array or closure. */
function parts(array $tokens, string $separator): array
{
    $result = [];
    $start = $depth = 0;
    foreach ($tokens as $i => $token) {
        if ($token->is([ord('('), ord('['), ord('{'), T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
            $depth++;
        } elseif ($token->is([ord(')'), ord(']'), ord('}')])) {
            $depth--;
        } elseif ($depth === 0 && $token->id === ord($separator)) {
            $result[] = array_slice($tokens, $start, $i - $start);
            $start = $i + 1;
        }
    }
    $result[] = array_slice($tokens, $start);
    return $result;
}

function literal(PhpToken $token): ?string
{
    if ($token->id !== T_CONSTANT_ENCAPSED_STRING) {
        return null;
    }
    $text = substr($token->text, 1, -1);
    if ($token->text[0] === "'") {
        return strtr($text, ["\\'" => "'", "\\\\" => "\\"]);
    }
    return preg_replace_callback('/\\\\(?:[nrtvef$"\\\\]|[0-7]{1,3}|x[0-9a-fA-F]{1,2})/',
        static fn($match) => stripcslashes($match[0]), $text);
}

/** Return a literal string or a complete flat list of literal strings. */
function declaration(array $expr): string|array|null
{
    if (count($expr) === 1) {
        return literal($expr[0]);
    }
    if ($expr[0]->is(T_ARRAY)) {
        array_shift($expr);
    } elseif (!$expr[0]->is('[')) {
        return null;
    }
    if (!$expr[0]->is(['[', '(']) || !end($expr)->is([']', ')'])) {
        return null;
    }
    $values = [];
    foreach (parts(array_slice($expr, 1, -1), ',') as $item) {
        if (!$item) {
            continue;
        }
        if (count($item) !== 1 || literal($item[0]) === null) {
            return null;
        }
        $values[] = literal($item[0]);
    }
    return $values;
}

/** Record the matching bracket and constants per lexical block, including forward references. */
function index_tokens(array $tokens): array
{
    $pairs = $constants = $stack = [];
    foreach ($tokens as $i => $token) {
        if ($token->is([ord('('), ord('['), ord('{'), T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
            $stack[] = $i;
        } elseif ($token->is([ord(')'), ord(']'), ord('}')])) {
            $pairs[array_pop($stack)] = $i;
        } elseif ($stack && $token->id === T_CONST && ($tokens[$i + 2]->text ?? '') === '=') {
            $end = $i + 3;
            while (isset($tokens[$end]) && $tokens[$end]->text !== ';') {
                $end++;
            }
            $value = declaration(array_slice($tokens, $i + 3, $end - $i - 3));
            if ($value !== null) {
                $constants[end($stack)][$tokens[$i + 1]->text] = $value;
            }
        }
    }
    return [$pairs, $constants];
}

/** Never expose an arbitrary expression or the rest of the call in the inventory. */
function names(array $expr, array $constants, array $bindings): array
{
    $text = implode('', array_column($expr, 'text'));
    if (count($expr) === 1) {
        $value = literal($expr[0]);
        if ($value !== null) {
            return [$value];
        }
        if (isset($bindings[$text])) {
            return $bindings[$text];
        }
        if ($expr[0]->id === T_VARIABLE) {
            return ["@dynamic:$text"];
        }
    }
    if (preg_match('/^(?:self|static)::([A-Z][A-Z0-9_]*)$/D', $text, $match)) {
        $name = $constants[$match[1]] ?? null;
        return [is_string($name) ? $name : '@constant:self::' . $match[1]];
    }
    if (preg_match('/^(?:[a-zA-Z_\\\\][a-zA-Z0-9_\\\\]*::)?[A-Z][A-Z0-9_]*$/D', $text)) {
        return ["@constant:$text"];
    }
    $conditional = parts($expr, '?');
    if (count($conditional) === 2) {
        $choices = parts($conditional[1], ':');
        if (count($choices) === 2 && $choices[0]) {
            return array_merge(names($choices[0], $constants, $bindings), names($choices[1], $constants, $bindings));
        }
    }
    $chunks = parts($expr, '.');
    $dynamic = '@dynamic:' . substr(hash('sha256', $text), 0, 12);
    if (count($chunks) === 1) {
        return [str_starts_with($text, '"wp_ajax_') ? 'wp_ajax_' . $dynamic : $dynamic];
    }
    $result = '';
    foreach ($chunks as $chunk) {
        $values = names($chunk, $constants, $bindings);
        $result .= count($values) === 1 ? $values[0] : $dynamic;
    }
    return [$result];
}

function calls(string $file): Generator
{
    $tokens = array_values(array_filter(PhpToken::tokenize(file_get_contents($file), TOKEN_PARSE),
        static fn(PhpToken $token) => !$token->isIgnorable()));
    [$pairs, $declarations] = index_tokens($tokens);
    $constants = $bindings = $loops = $restore = [];
    foreach ($tokens as $i => $token) {
        if (isset($restore[$i])) {
            // A nested loop can invalidate a variable in the enclosing PHP scope.
            [$constants, $outer] = $restore[$i];
            $bindings = array_intersect_key($outer, $bindings);
        }
        if (isset($declarations[$i]) || isset($loops[$i])) {
            $restore[$pairs[$i]] = [$constants, $bindings];
            $constants = $declarations[$i] ?? $constants;
            $bindings = ($loops[$i] ?? []) + $bindings;
        }
        // A callback can shadow a loop variable or capture it by reference.
        // Stop inferring its values for the rest of this loop, including the callback.
        if ($bindings && $token->is([T_FUNCTION, T_FN])) {
            $bindings = [];
        }
        if ($token->id === T_FOREACH) {
            $end = $pairs[$i + 1];
            $head = array_slice($tokens, $i + 2, $end - $i - 2);
            if (count($head) === 5 && $head[0]->text === 'self' && $head[1]->id === T_DOUBLE_COLON
                && $head[3]->id === T_AS && $head[4]->id === T_VARIABLE && $tokens[$end + 1]->text === '{') {
                $values = $constants[$head[2]->text] ?? null;
                $loops[$end + 1] = [$head[4]->text => is_array($values) ? $values : ["@dynamic:{$head[4]->text}"]];
            }
            continue;
        }
        if ($token->id === T_VARIABLE && isset($bindings[$token->text])
            && ($tokens[$i + 1]->is(['=', T_CONCAT_EQUAL, '[']) || $tokens[$i - 1]->is([T_AS, T_DOUBLE_ARROW, T_UNSET]))) {
            unset($bindings[$token->text]);
        }
        if (!$token->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
            continue;
        }
        $api = strtolower(ltrim($token->text, '\\'));
        if (!isset(TARGETS[$api]) || ($tokens[$i + 1]->text ?? '') !== '(' ||
            ($i && $tokens[$i - 1]->is([T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]))) {
            continue;
        }
        [$kind, $position, $parameter] = TARGETS[$api];
        $args = arguments(array_slice($tokens, $i + 2, $pairs[$i + 1] - $i - 2));
        $expr = $args[$parameter] ?? $args[$position] ?? [];
        if (!$expr || (count($expr) === 1 && $expr[0]->id === T_ELLIPSIS)) {
            continue;
        }
        foreach (names($expr, $constants, $bindings) as $name) {
            if ($api === 'add_action' && !str_starts_with($name, 'wp_ajax_')) {
                continue;
            }
            if ($api === 'register_rest_route') {
                $namespaces = names($args['route_namespace'] ?? $args[0] ?? [], $constants, $bindings);
                $namespace = count($namespaces) === 1 ? $namespaces[0] : '@dynamic:namespace';
                $name = rtrim($namespace, '/') . '/' . ltrim($name, '/');
            }
            $resolved = !str_contains($name, '@constant:') && !str_contains($name, '@dynamic:');
            $line = $token->line;
            yield [$kind, compact('name', 'resolved', 'api', 'file', 'line')];
        }
    }
}

foreach (json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR) as $path) {
    foreach (calls($path) as $row) {
        echo json_encode($row, JSON_THROW_ON_ERROR), "\n";
    }
}
