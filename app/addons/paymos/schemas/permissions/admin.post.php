<?php

declare(strict_types=1);

defined('BOOTSTRAP') or die('Access denied');

$schema['paymos']['permissions'] = 'manage_payments';
$schema['paymos']['modes']['connect_start']['permissions'] = 'manage_payments';
$schema['paymos']['modes']['connect_poll']['permissions'] = 'manage_payments';
$schema['paymos']['modes']['refunds']['permissions'] = 'edit_order';
$schema['paymos']['modes']['refund']['permissions'] = 'edit_order';
$schema['paymos']['modes']['refund_reconcile']['permissions'] = 'edit_order';

return $schema;
