<?php

namespace Tests\Unit\Services;

use App\Models\Server;
use App\Services\ServerService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ServerServiceVersionTest extends TestCase
{
    public function test_get_available_users_version_returns_zero_when_no_groups(): void
    {
        $node = new Server();
        $node->group_ids = [];

        $this->assertSame(0, ServerService::getAvailableUsersVersion($node));
    }

    public function test_build_node_config_version_is_stable_per_node(): void
    {
        $node = new Server();
        $node->type = 'vmess';
        $node->id = 7;
        $node->updated_at = 1784550000;

        $this->assertSame('vmess-7-1784550000', ServerService::buildNodeConfigVersion($node));
    }
}
