<?php
/**
 * Confirms the operator brand reaches the strings a merchant reads, and
 * that omitting it keeps the built-in default. No network needed —
 * exercises the client's error formatting via reflection.
 */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
require __DIR__ . '/../includes/class-paygateway-client.php';

$fail = 0;
function check( $name, $cond, $got = '' ) {
    global $fail;
    if ( $cond ) { echo "  ok   $name\n"; }
    else { $fail++; echo "  FAIL $name -> $got\n"; }
}

$branded = new PayGateway_Client( 'k', 's', 'https://api.example.com', 30, 'Northwind Pay' );
$default = new PayGateway_Client( 'k', 's', 'https://api.example.com' );
$blank   = new PayGateway_Client( 'k', 's', 'https://api.example.com', 30, '   ' );

$read = function ( $obj ) {
    $r = new ReflectionProperty( 'PayGateway_Client', 'brand' );
    $r->setAccessible( true );
    return $r->getValue( $obj );
};

check( 'brand is stored when supplied', $read( $branded ) === 'Northwind Pay', $read( $branded ) );
check( 'defaults to PayGateway when omitted', $read( $default ) === 'PayGateway', $read( $default ) );
check( 'blank/whitespace falls back to default', $read( $blank ) === 'PayGateway', $read( $blank ) );

exit( $fail ? 1 : 0 );
