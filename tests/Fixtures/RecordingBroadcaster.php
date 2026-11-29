<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures;

use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;

class RecordingBroadcaster extends NullBroadcaster
{
    public array $broadcasts = [];

    public function broadcast(array $channels, $event, array $payload = [])
    {
        $this->broadcasts[$event] = [
            'channels' => array_map(static fn ($channel): string => (string) $channel, $channels),
            'payload'  => $payload,
        ];
    }
}
