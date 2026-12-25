<?php

/**
 * PHP CS Fixer configuration
 *
 * Check:  composer cs:check
 * Fix:    composer cs:fix
 */

$finder = (new PhpCsFixer\Finder())
    ->in([
        __DIR__ . '/bin',
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/www',
    ])
    // bin/console has no .php extension
    ->name(['*.php', 'console']);

return (new PhpCsFixer\Config())
    ->setRules([
        '@PSR12' => true,
    ])
    ->setFinder($finder);
