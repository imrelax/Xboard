<?php

namespace Tests\Unit\Services;

use App\Services\ServerService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ServerServiceIdempotencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function isDuplicate(int $nodeId, array $data): bool
    {
        $method = new \ReflectionMethod(ServerService::class, 'isDuplicateTraffic');
        $method->setAccessible(true);

        return $method->invoke(null, $nodeId, $data);
    }

    public function test_first_report_is_not_duplicate(): void
    {
        $data = [123 => [100, 200], 456 => [300, 400]];

        $this->assertFalse($this->isDuplicate(1, $data));
    }

    public function test_same_content_second_time_is_duplicate(): void
    {
        $data = [123 => [100, 200], 456 => [300, 400]];

        $this->assertFalse($this->isDuplicate(1, $data), '首次上报不应判重');
        $this->assertTrue($this->isDuplicate(1, $data), '完全相同内容的重试应判重');
        $this->assertTrue($this->isDuplicate(1, $data), '连续多次重试仍应判重');
    }

    public function test_same_content_different_key_order_is_duplicate(): void
    {
        $first = [123 => [100, 200], 456 => [300, 400]];
        $second = [456 => [300, 400], 123 => [100, 200]];

        $this->assertFalse($this->isDuplicate(1, $first));
        $this->assertTrue($this->isDuplicate(1, $second), '键顺序不同但内容相同应判重');
    }

    public function test_different_content_is_not_duplicate(): void
    {
        $this->assertFalse($this->isDuplicate(1, [123 => [100, 200]]));
        $this->assertFalse($this->isDuplicate(1, [123 => [101, 200]]), '流量不同不应判重');
        $this->assertFalse($this->isDuplicate(1, [123 => [100, 201]]), '流量不同不应判重');
        $this->assertFalse($this->isDuplicate(1, [124 => [100, 200]]), '用户不同不应判重');
    }

    public function test_different_node_is_not_duplicate(): void
    {
        $data = [123 => [100, 200]];

        $this->assertFalse($this->isDuplicate(1, $data));
        $this->assertFalse($this->isDuplicate(2, $data), '不同节点的相同内容不应互相判重');
        $this->assertTrue($this->isDuplicate(1, $data), '同节点再次相同内容应判重');
    }
}
