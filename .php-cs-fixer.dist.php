<?php

declare(strict_types=1);

$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__)
    ->path(['src/', 'lib/', 'tests/'])
    ->exclude(['tests/spec', 'tests/wasi-testsuite', 'tests/wasmtime-testsuite', 'tests/wasmer-testsuite', 'var', 'vendor'])
    ->append([__FILE__, __DIR__.'/bin/unwasm']);

return (new PhpCsFixer\Config())
    // PER-CS, with the Symfony rules on top (they win where the two differ)
    ->setRules([
        '@PER-CS3x0' => true,
        '@Symfony' => true,
        // keep inline @var types for PHPStan, also on a returned value
        'phpdoc_to_comment' => ['allow_before_return_statement' => true],
    ])
    // the rules do not depend on the PHP version running the fixer
    ->setUnsupportedPhpVersionAllowed(true)
    ->setFinder($finder);
