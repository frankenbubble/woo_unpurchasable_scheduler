<?php
/**
 * Usage (inside container): wp eval-file /tests/runner.php <test_name|list>
 * Prints a single line: PASS|FAIL|ERROR <name> [message]
 */
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/tests.php';

$name = isset( $args[0] ) ? $args[0] : 'list';

if ( 'list' === $name ) {
    foreach ( get_defined_functions()['user'] as $fn ) {
        if ( 0 === strpos( $fn, 'test_' ) ) {
            echo $fn, "\n";
        }
    }
    return;
}

if ( ! function_exists( $name ) ) {
    echo "ERROR $name unknown test\n";
    return;
}

try {
    ww_reset();
    $name();
    echo "PASS $name\n";
} catch ( WW_Assertion_Failed $e ) {
    echo "FAIL $name ", $e->getMessage(), "\n";
} catch ( Throwable $e ) {
    echo "ERROR $name ", get_class( $e ), ': ', $e->getMessage(), ' @ ', basename( $e->getFile() ), ':', $e->getLine(), "\n";
} finally {
    ww_reset();
}
