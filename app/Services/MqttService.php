<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\ConnectionSettings;

class MqttService
{
    public function publish(string $topic, array $payload): void
    {
        if (!config('mqtt.enabled', true) || empty(config('mqtt.host'))) {
            Log::info("MQTT publishing skipped because MQTT is disabled or host is empty for topic {$topic}");
            return;
        }

        $client = new MqttClient(
            config('mqtt.host'),
            (int) config('mqtt.port'),
            config('mqtt.client_id') . '-' . Str::uuid()
        );

        $settings = (new ConnectionSettings)
            ->setUsername(config('mqtt.username'))
            ->setPassword(config('mqtt.password'))
            ->setUseTls(true)
            ->setTlsVerifyPeer(config('mqtt.tls_verify_peer', false))
            ->setTlsVerifyPeerName(config('mqtt.tls_verify_peer_name', false))
            ->setKeepAliveInterval(60)
            ->setConnectTimeout(5);

        try {
            $client->connect($settings, true);

            // QoS 1 (at-least-once) is the required delivery guarantee for device
            // commands; config('mqtt.qos') is 0 and must not be used here.
            $client->publish(
                $topic,
                json_encode($payload, JSON_THROW_ON_ERROR),
                1,
                (bool) config('mqtt.retain')
            );

        } catch (\Throwable $e) {
            Log::error('MQTT publish failed', [
                'topic' => $topic,
                'error' => $e->getMessage(),
            ]);

            throw $e;

        } finally {
            try {
                if ($client->isConnected()) {
                    $client->disconnect();
                }
            } catch (\Throwable $e) {
                // A failed disconnect must not replace the original publish outcome
                // (success or the re-thrown failure above); it is only logged.
                Log::warning('MQTT disconnect after publish failed', [
                    'topic' => $topic,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
