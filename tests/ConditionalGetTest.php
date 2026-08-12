<?php

namespace MxApi\Tests;

use MxApi\Core\Config;
use MxApi\Core\Endpoint\AbstractEndpoint;
use MxApi\Core\Endpoint\EndpointContext;
use MxApi\Core\Http\Request;
use MxApi\Core\Http\Response;
use MxApi\Core\Kernel;
use MxApi\Core\Platform\PlatformUser;
use MxApi\Endpoint\Auth\TokenEndpoint;
use MxApi\Tests\Fake\FakePlatform;
use PHPUnit\Framework\TestCase;

/**
 * Условный GET: ETag + If-None-Match → 304.
 *
 * Смысл — инкрементальная выгрузка: интеграция опрашивает большой справочник
 * по расписанию, и без 304 каждый опрос тянет мегабайты ради ответа «ничего не
 * изменилось».
 */
class ConditionalGetTest extends TestCase
{
    /** @var FakePlatform */
    private $platform;

    protected function setUp(): void
    {
        VersionedCatalogEndpoint::$etag = 'v1';
        $this->platform = new FakePlatform();
        $this->platform->users = [new PlatformUser(2, 'manager', false, true, false)];
        $this->platform->passwords = ['manager' => 'secret'];
        $this->platform->permissions = [
            '2|mxapi_auth_token' => true,
            '2|mxapi_demo_read' => true,
        ];
    }

    public function testFirstRequestReturnsDataWithEtag()
    {
        $kernel = $this->boot();
        $response = $this->call($kernel, $this->issueToken($kernel));

        $this->assertSame(200, $response->getStatus());
        $this->assertSame('"v1"', $response->getHeaders()['ETag'], 'Кавычки проставляет withEtag');
        $this->assertNotEmpty($response->getPayload()['data']);
    }

    public function testSameEtagGivesNotModifiedWithoutBody()
    {
        $kernel = $this->boot();
        $response = $this->call($kernel, $this->issueToken($kernel), '"v1"');

        $this->assertSame(304, $response->getStatus());
        $this->assertNull($response->getPayload(), 'У 304 тела быть не должно');
        $this->assertSame('"v1"', $response->getHeaders()['ETag']);
    }

    public function testChangedDataGivesFullResponse()
    {
        $kernel = $this->boot();
        $token = $this->issueToken($kernel);

        VersionedCatalogEndpoint::$etag = 'v2';
        $response = $this->call($kernel, $token, '"v1"');

        $this->assertSame(200, $response->getStatus());
        $this->assertSame('"v2"', $response->getHeaders()['ETag']);
    }

    /**
     * Сравнение для условного GET слабое (RFC 9110 §8.8.3.2): W/"v1" и "v1" —
     * одно и то же. Строгое сравнение здесь дало бы вечные 200.
     */
    public function testWeakValidatorMatchesStrongOne()
    {
        $kernel = $this->boot();
        $response = $this->call($kernel, $this->issueToken($kernel), 'W/"v1"');

        $this->assertSame(304, $response->getStatus());
    }

    public function testListOfEtagsMatches()
    {
        $kernel = $this->boot();
        $response = $this->call($kernel, $this->issueToken($kernel), '"old", "v1"');

        $this->assertSame(304, $response->getStatus());
    }

    public function testWildcardMatches()
    {
        $kernel = $this->boot();
        $response = $this->call($kernel, $this->issueToken($kernel), '*');

        $this->assertSame(304, $response->getStatus());
    }

    /**
     * Эндпоинт без ETag ведёт себя как раньше: условный GET не должен менять
     * поведение тех, кто про него не знает.
     */
    public function testEndpointWithoutEtagIsUnaffected()
    {
        VersionedCatalogEndpoint::$etag = '';
        $kernel = $this->boot();
        $response = $this->call($kernel, $this->issueToken($kernel), '"v1"');

        $this->assertSame(200, $response->getStatus());
    }

    /**
     * В аудите должен стоять статус, который реально ушёл клиенту.
     */
    public function testJournalRecordsNotModifiedStatus()
    {
        $kernel = $this->boot(['log_reads' => true]);
        $token = $this->issueToken($kernel);
        $this->platform->journal = [];

        $this->call($kernel, $token, '"v1"');

        $entry = end($this->platform->journal);
        $this->assertSame('demo.catalog', $entry['endpoint']);
        $this->assertSame(304, $entry['status']);
    }

    /**
     * @param array $config
     * @return Kernel
     */
    private function boot(array $config = [])
    {
        $kernel = new Kernel($this->platform, new Config($config));
        $kernel->boot([
            new TokenEndpoint($kernel->getTokenService()),
            new VersionedCatalogEndpoint(),
        ]);

        return $kernel;
    }

    private function issueToken(Kernel $kernel)
    {
        $response = $kernel->handle(new Request('POST', '/auth/token', [], [
            'username' => 'manager',
            'password' => 'secret',
            'scope' => 'demo.read',
        ], [], '127.0.0.1'));

        $this->assertSame(200, $response->getStatus(), json_encode($response->getPayload()));

        return $response->getPayload()['data']['access_token'];
    }

    private function call(Kernel $kernel, $token, $ifNoneMatch = '')
    {
        $headers = ['authorization' => 'Bearer ' . $token];
        if ($ifNoneMatch !== '') {
            $headers['if-none-match'] = $ifNoneMatch;
        }

        return $kernel->handle(new Request('GET', '/demo/catalog', [], [], $headers, '127.0.0.1'));
    }
}

/**
 * Читающий эндпоинт с версией данных: ETag считает он сам — только он знает,
 * из чего складывается версия.
 */
class VersionedCatalogEndpoint extends AbstractEndpoint
{
    /** @var string Пустая строка — эндпоинт версию не отдаёт. */
    public static $etag = 'v1';

    protected function describe()
    {
        return [
            'id' => 'demo.catalog',
            'title' => 'Каталог',
            'path' => '/demo/catalog',
            'methods' => ['GET'],
            'scope' => 'demo.read',
            'permission' => 'mxapi_demo_read',
        ];
    }

    public function handle(Request $request, EndpointContext $context)
    {
        return Response::success([['id' => 1], ['id' => 2]])->withEtag(self::$etag);
    }
}
