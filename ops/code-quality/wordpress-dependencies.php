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

    public function enterNode(Node $node): void
    {
        if ($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassLike) {
            if ($node->namespacedName) {
                $prefix = $node instanceof Stmt\Function_ ? 'function:' : 'class:';
                $this->defines[] = $prefix . $node->namespacedName->toLowerString();
            }
        }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Name) {
            $this->uses['function:' . $node->name->toLowerString()] = $node->getStartLine();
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

    private function useClass(Node $name): void
    {
        if ($name instanceof Name && !$name->isSpecialClassName()) {
            $this->uses['class:' . $name->toLowerString()] = $name->getStartLine();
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
    echo json_encode([$name, $references->defines, $references->uses], JSON_THROW_ON_ERROR), "\n";
}
