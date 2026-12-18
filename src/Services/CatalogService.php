<?php

namespace Airalo\Services;

use Airalo\Config;
use Airalo\Constants\ApiConstants;
use Psr\SimpleCache\CacheInterface;
use Airalo\Helpers\CacheTrait;
use Airalo\Exceptions\AiraloException;
use Airalo\Helpers\EasyAccess;
use Airalo\Resources\CurlResource;

class CatalogService
{
    use CacheTrait;
    private Config $config;

    private CurlResource $curl;
    private string $baseUrl;
    private string $accessToken;

    /**
     * @param Config $config
     * @param CurlResource $curl
     * @param string $accessToken
     * @param CacheInterface|null $cache
     */
    public function __construct(
        Config $config,
        CurlResource $curl,
        string $accessToken,
        ?CacheInterface $cache = null
    ) {
        if (!$accessToken) {
            throw new AiraloException('Invalid access token please check your credentials');
        }

        $this->config = $config;
        $this->curl = $curl;
        $this->accessToken = $accessToken;
        $this->baseUrl = $this->config->getUrl();
        $this->cache = $cache ?? new \Airalo\Helpers\FilesystemCache();
    }

    /**
     * Fetch the package overrides, paginating through every page.
     *
     * The result carries `meta.total` (expected total reported by the API) and
     * `meta.received` (number of records actually collected).
     *
     * @param array{page?: int, limit?: int} $params
     * @return EasyAccess|null
     * @throws AiraloException if any page responds with a non-2xx status or an unreadable body.
     *                         Failed or partial results are never cached.
     */
    public function catalogsBulk(array $params): ?EasyAccess
    {
        $url = $this->buildUrl();

        $result = $this->cacheRemember(function () use ($url, $params) {
            $currentPage = (int) ($params['page'] ?? 1);
            $result = ['data' => [], 'meta' => ['total' => null, 'received' => 0]];

            while (true) {
                $pageUrl = $currentPage ? $url . "&page=$currentPage" : $url;

                $response = $this->curl->setHeaders([
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $this->accessToken,
                ])->get($pageUrl);

                if (!$response || $this->curl->code < 200 || $this->curl->code >= 300) {
                    throw new AiraloException(
                        'Catalog overrides fetch failed on page ' . $currentPage
                        . ', status code: ' . $this->curl->code
                        . ', received ' . count($result['data'])
                        . ' of ' . ($result['meta']['total'] ?? 'unknown') . ' records'
                        . ', response: ' . $response
                    );
                }

                $response = json_decode($response, true);

                if (!is_array($response)) {
                    throw new AiraloException(
                        'Catalog overrides fetch failed on page ' . $currentPage . ': invalid JSON response'
                    );
                }

                if (isset($response['meta']['total'])) {
                    $result['meta']['total'] = (int) $response['meta']['total'];
                }

                if (empty($response['data'])) {
                    break;
                }

                $result['data'] = array_merge($result['data'], $response['data']);

                if (isset($params['limit']) && count($result['data']) >= $params['limit']) {
                    break;
                }

                if (($response['meta']['last_page'] ?? null) == $currentPage) {
                    break;
                }

                $currentPage++;
            }

            $result['meta']['received'] = count($result['data']);

            return count($result['data']) ? new EasyAccess($result) : null;
        }, $this->getKey($url, $params), 3600);

        return $result instanceof EasyAccess ? $result : null;
    }

    private function getKey(string $url, array $params): string
    {
        return md5($url . json_encode($params) . json_encode($this->config->getHttpHeaders())  . $this->accessToken);
    }

    private function buildUrl(): string
    {
        return $this->baseUrl . ApiConstants::OVERRIDE_SLUG . '?';
    }
}
