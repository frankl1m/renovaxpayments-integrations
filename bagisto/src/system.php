<?php

$field = fn (string $name, string $type, array $more = []) => $more + [
    'name'          => $name,
    'title'         => 'renovax::app.'.$name,
    'type'          => $type,
    'channel_based' => false,
    'locale_based'  => false,
] + ($name === 'active' ? [] : ['depends' => 'active:1']);

return [[
    'key'    => 'sales.payment_methods.renovax',
    'name'   => 'RENOVAX Payments',
    'info'   => 'renovax::app.info',
    'sort'   => 0,
    'fields' => [
        $field('active', 'boolean', ['channel_based' => true]),
        $field('title', 'text', ['channel_based' => true, 'locale_based' => true, 'default' => 'RENOVAX Payments']),
        $field('description', 'textarea', ['channel_based' => true, 'locale_based' => true]),
        $field('api_base', 'text', ['default' => 'https://payments.renovax.net', 'validation' => 'url']),
        $field('token', 'password', ['info' => 'renovax::app.token-info']),
        $field('webhook_secret', 'password', ['info' => 'renovax::app.webhook-secret-info']),
        $field('ttl', 'text', ['default' => '15', 'validation' => 'numeric|min:1|max:1440']),
        $field('auto_refund', 'boolean', ['default' => true, 'info' => 'renovax::app.auto_refund-info']),
        $field('sort', 'text', ['default' => '1', 'validation' => 'numeric']),
    ],
]];
