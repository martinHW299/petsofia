<?php

define('_PS_VERSION_', '1.7.8.2');
require_once dirname(__DIR__) . '/modules/redenlace/classes/RedEnlaceRetryPolicy.php';

$policy = new RedEnlaceRetryPolicy();
$cases = array(
    array('PENDIENTE', true, RedEnlaceRetryPolicy::REUSE),
    array('PENDIENTE', false, RedEnlaceRetryPolicy::VERIFY_OR_CANCEL),
    array('CANCELADO', true, RedEnlaceRetryPolicy::CREATE),
    array('EXPIRADO', false, RedEnlaceRetryPolicy::CREATE),
    array('PAGADO', false, RedEnlaceRetryPolicy::PAID),
    array('ERROR', true, RedEnlaceRetryPolicy::REVIEW),
    array(null, false, RedEnlaceRetryPolicy::REVIEW),
    array('UNKNOWN', true, RedEnlaceRetryPolicy::REVIEW)
);
foreach ($cases as $case) {
    if ($policy->decide($case[0], $case[1]) !== $case[2]) {
        fwrite(STDERR, "RedEnlace retry policy test failed.\n");
        exit(1);
    }
}
echo "RedEnlace retry policy tests passed.\n";
