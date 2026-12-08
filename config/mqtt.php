<?php

declare(strict_types=1);

return [
    'host' => env('MQTT_HOST'),
    'port' => (int) env('MQTT_PORT', 8883),
    'client_id' => env('MQTT_CLIENT_ID', 'laravel-client'),
    'username' => env('MQTT_USERNAME'),
    'password' => env('MQTT_PASSWORD'),
    'qos' => 1,
    'retain' => false,
    'tls_verify_peer' => (bool) env('MQTT_TLS_VERIFY_PEER', false),
    'tls_verify_peer_name' => (bool) env('MQTT_TLS_VERIFY_PEER_NAME', false),
    'enabled' => (bool) env('MQTT_ENABLED', true),
];
