<?php

namespace Airalo\Tests\Services;

use Airalo\Config;
use Airalo\Exceptions\AiraloException;
use Airalo\Helpers\EasyAccess;
use Airalo\Resources\CurlResource;
use Airalo\Services\CatalogService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

class CatalogServiceTest extends TestCase
{
    /** @var MockObject&CurlResource */
    private $curl;

    /** @var MockObject&CacheInterface */
    private $cache;

    private CatalogService $service;

    protected function setUp(): void
    {
        $config = $this->getMockBuilder(Config::class)
            ->setConstructorArgs(['data' => ['client_id' => 'test', 'client_secret' => 'test']])
            ->getMock();
        $config->method('getUrl')->willReturn('https://example.test/');
        $config->method('getHttpHeaders')->willReturn([]);

        $this->curl = $this->getMockBuilder(CurlResource::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['setHeaders', '__call'])
            ->getMock();
        $this->curl->method('setHeaders')->willReturnSelf();

        $this->cache = $this->createMock(CacheInterface::class);
        $this->cache->method('get')->willReturnArgument(1);

        $this->service = new CatalogService($config, $this->curl, 'mocked-access-token', $this->cache);
    }

    /**
     * @param array<int, array{0: int, 1: string}> $pages [status code, body] per request
     */
    private function respondWith(array $pages): void
    {
        // CurlResource::get() is private and reached through __call(), so that is what gets stubbed.
        $this->curl->method('__call')->willReturnCallback(function (string $method) use (&$pages) {
            $this->assertSame('get', $method);
            [$code, $body] = array_shift($pages);
            $this->curl->code = $code;

            return $body;
        });
    }

    private function page(int $lastPage, int $total, int $count): string
    {
        return (string) json_encode([
            'data' => array_fill(0, $count, ['id' => 'x']),
            'meta' => ['last_page' => $lastPage, 'total' => $total],
        ]);
    }

    public function testCompleteFetchIsReturnedAndCachedWithTotals(): void
    {
        $this->respondWith([
            [200, $this->page(2, 3, 2)],
            [200, $this->page(2, 3, 1)],
        ]);
        $this->cache->expects($this->once())->method('set');

        $result = $this->service->catalogsBulk(['page' => 1]);

        $this->assertInstanceOf(EasyAccess::class, $result);
        $this->assertCount(3, $result['data']);
        $this->assertSame(3, $result['meta']['total']);
        $this->assertSame(3, $result['meta']['received']);
    }

    public function testNon2xxMidPaginationThrowsAndNothingIsCached(): void
    {
        $this->respondWith([
            [200, $this->page(3, 6, 2)],
            [429, '{"message":"Too Many Requests"}'],
        ]);
        $this->cache->expects($this->never())->method('set');

        $this->expectException(AiraloException::class);
        $this->expectExceptionMessageMatches('/status code: 429.*received 2 of 6/');

        $this->service->catalogsBulk(['page' => 1]);
    }

    public function testEmptyResponseThrowsAndNothingIsCached(): void
    {
        $this->respondWith([[0, '']]);
        $this->cache->expects($this->never())->method('set');

        $this->expectException(AiraloException::class);

        $this->service->catalogsBulk(['page' => 1]);
    }

    public function testInvalidJsonThrowsAndNothingIsCached(): void
    {
        $this->respondWith([[200, 'not json']]);
        $this->cache->expects($this->never())->method('set');

        $this->expectException(AiraloException::class);

        $this->service->catalogsBulk(['page' => 1]);
    }

    public function testNoRecordsReturnsNullAndIsNotCached(): void
    {
        $this->respondWith([[200, '{"data":[],"meta":{"last_page":1,"total":0}}']]);
        $this->cache->expects($this->never())->method('set');

        $this->assertNull($this->service->catalogsBulk(['page' => 1]));
    }
}
