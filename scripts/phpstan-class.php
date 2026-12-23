<?php

declare(strict_types=1);

// PHPStan does not discover classes declared inside WordPress init callbacks.
// Supply the exact declaration as a scan file while analysing the original file.
function paymentGatewayClassDeclaration(string $source): string
{
    $tokens = PhpToken::tokenize($source, TOKEN_PARSE);
    $declarations = array();
    foreach ($tokens as $index => $token) {
        if ($token->id !== T_CLASS) { continue; }
        $cursor = $index + 1;
        while (isset($tokens[$cursor]) && in_array($tokens[$cursor]->id, array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) { $cursor++; }
        if (($tokens[$cursor]->text ?? '') !== 'WooCommerce_Payment_Gateway_App') { continue; }
        while (isset($tokens[$cursor]) && $tokens[$cursor]->text !== '{') { $cursor++; }
        $depth = 0;
        for (; isset($tokens[$cursor]); $cursor++) {
            $current = $tokens[$cursor];
            if ($current->id === ord('{') || in_array($current->id, array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true)) { $depth++; }
            if ($current->id === ord('}') && --$depth === 0) {
                $declarations[] = substr($source, $token->pos, $current->pos + 1 - $token->pos);
                break;
            }
        }
    }
    if (count($declarations) !== 1) { throw new RuntimeException('Expected exactly one WooCommerce gateway class.'); }
    return "<?php\n" . $declarations[0] . "\n";
}

if (realpath($argv[0] ?? '') === __FILE__) {
    if ($argc !== 3) { throw new InvalidArgumentException('Usage: phpstan-class.php <plugin.php> <output.php>'); }
    $source = file_get_contents($argv[1]);
    if ($source === false || file_put_contents($argv[2], paymentGatewayClassDeclaration($source)) === false) {
        throw new RuntimeException('Cannot write the PHPStan class declaration.');
    }
}
