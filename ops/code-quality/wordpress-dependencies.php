<?php
/** Resolve named references statically. Never include a WordPress source file. */
declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

require __DIR__ . '/../../vendor/autoload.php';

final class References extends NodeVisitorAbstract
{
    public array $defines = [];
    public array $uses = [];
    public array $fallbacks = [];

    public function enterNode(Node $node): void
    {
        if ($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassLike) {
            if ($node->namespacedName) {
                $prefix = $node instanceof Stmt\Function_ ? 'function:' : 'class:';
                $this->defines[] = $prefix . $node->namespacedName->toLowerString();
            }
        }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Name) {
            // An unqualified call looks in its namespace before the global scope.
            $local = $node->name->getAttribute('namespacedName');
            $symbol = 'function:' . ($local ?? $node->name)->toLowerString();
            $this->uses[$symbol] = $node->getStartLine();
            if ($local !== null) {
                $this->fallbacks[$symbol] = 'function:' . $node->name->toLowerString();
            }
        }
        if ($node instanceof Node\Param || $node instanceof Stmt\Property || $node instanceof Stmt\ClassConst) {
            $this->useClass($node->type);
        }
        if ($node instanceof Node\FunctionLike) {
            $this->useClass($node->getReturnType());
        }
        if ($node instanceof Stmt\Catch_) {
            foreach ($node->types as $type) {
                $this->useClass($type);
            }
        }
        if ($node instanceof Node\Attribute) {
            $this->useClass($node->name);
        }
        if ($node instanceof Expr\New_ || $node instanceof Expr\StaticCall ||
            $node instanceof Expr\ClassConstFetch || $node instanceof Expr\StaticPropertyFetch ||
            $node instanceof Expr\Instanceof_) {
            $this->useClass($node->class);
        }
        if ($node instanceof Stmt\TraitUse || $node instanceof Stmt\ClassLike) {
            foreach ([...($node->traits ?? []), ...($node->implements ?? [])] as $name) {
                $this->useClass($name);
            }
            $parents = $node->extends ?? [];
            foreach (is_array($parents) ? $parents : [$parents] as $parent) {
                $this->useClass($parent);
            }
        }
    }

    private function useClass(?Node $name): void
    {
        if ($name instanceof Name && !$name->isSpecialClassName()) {
            $this->uses['class:' . $name->toLowerString()] = $name->getStartLine();
        } elseif ($name instanceof Node\NullableType) {
            $this->useClass($name->type);
        } elseif ($name instanceof Node\UnionType || $name instanceof Node\IntersectionType) {
            foreach ($name->types as $type) {
                $this->useClass($type);
            }
        }
    }
}

$parser = (new ParserFactory())->createForNewestSupportedVersion();
while (($line = fgets(STDIN)) !== false) {
    [$name, $code] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    $references = new References();
    try {
        $ast = $parser->parse($code);
        (new NodeTraverser(new NameResolver(), $references))->traverse($ast);
    } catch (PhpParser\Error $error) {
        fwrite(STDERR, "$name: {$error->getMessage()}\n");
        exit(2);
    }
    echo json_encode([$name, $references->defines, (object) $references->uses, (object) $references->fallbacks],
        JSON_THROW_ON_ERROR), "\n";
}
