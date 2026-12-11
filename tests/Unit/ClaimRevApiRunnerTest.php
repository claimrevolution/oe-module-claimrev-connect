<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevApiException;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\MockApiFactory;
use PHPUnit\Framework\TestCase;

/** The OpenEmrRunner endpoints (run URL registration). */
final class ClaimRevApiRunnerTest extends TestCase
{
    private const URL = 'https://emr.example.com/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php';

    public function testRegisterPostsTheAgreedBody(): void
    {
        $factory = MockApiFactory::withJson(['isError' => false, 'message' => 'Registered']);
        $result = $factory->api->registerRunner(self::URL, 'the-secret', '2.3.0', 'Main Clinic');

        self::assertSame(['isError' => false, 'message' => 'Registered'], $result);
        self::assertSame('POST', $factory->request()->getMethod());
        self::assertSame('/api/OpenEmrRunner/v1/Register', $factory->requestTarget());
        self::assertSame(
            ['runUrl' => self::URL, 'secret' => 'the-secret', 'moduleVersion' => '2.3.0', 'siteLabel' => 'Main Clinic'],
            $factory->requestBody()
        );
        self::assertSame('Bearer test-token', $factory->requestHeader('Authorization'));
    }

    public function testRegisterReportsTheServersRefusal(): void
    {
        $factory = MockApiFactory::withJson(['isError' => true, 'message' => 'Host is not public']);
        self::assertSame(
            ['isError' => true, 'message' => 'Host is not public'],
            $factory->api->registerRunner(self::URL, 's', '2.3.0', 'x')
        );
    }

    public function testRegister404KeepsTheStatusSoSetupCanSayItIsNotEnabledYet(): void
    {
        $factory = new MockApiFactory([new Response(404, [], '')]);
        try {
            $factory->api->registerRunner(self::URL, 'the-secret', '2.3.0', 'x');
            self::fail('expected ClaimRevApiException');
        } catch (ClaimRevApiException $e) {
            self::assertSame(404, $e->httpStatusCode);
            self::assertStringNotContainsString('the-secret', $e->getMessage());
        }
    }

    public function testRegisterServerErrorKeepsTheStatusAndBody(): void
    {
        $factory = new MockApiFactory([new Response(400, [], '{"isError":true,"message":"bad url"}')]);
        try {
            $factory->api->registerRunner(self::URL, 'the-secret', '2.3.0', 'x');
            self::fail('expected ClaimRevApiException');
        } catch (ClaimRevApiException $e) {
            self::assertSame(400, $e->httpStatusCode);
            self::assertStringContainsString('bad url', $e->responseBody);
        }
    }

    public function testTransportFailureNeverCarriesTheSecret(): void
    {
        $factory = new MockApiFactory([new ConnectException('cURL error 7: refused', new Request('POST', '/api/OpenEmrRunner/v1/Register'))]);
        try {
            $factory->api->registerRunner(self::URL, 'the-secret', '2.3.0', 'x');
            self::fail('expected ClaimRevApiException');
        } catch (ClaimRevApiException $e) {
            self::assertSame(0, $e->httpStatusCode);
            self::assertStringNotContainsString('the-secret', $e->getMessage());
        }
    }

    public function testUnregisterDeletesByRunUrl(): void
    {
        $factory = new MockApiFactory([new Response(200, [], '')]);
        $factory->api->unregisterRunner(self::URL);
        self::assertSame('DELETE', $factory->request()->getMethod());
        self::assertSame('/api/OpenEmrRunner/v1/Register?runUrl=' . rawurlencode(self::URL), $factory->requestTarget());
    }

    /** ASP.NET decodes the query once, so a %20 in the run URL must arrive as %2520. */
    public function testRunUrlWithEscapesIsEncodedOnceMoreForDeleteAndStatus(): void
    {
        $url = 'https://emr.example.com/oe/run.php?site=my%20clinic&x=1';
        $expected = 'runUrl=https%3A%2F%2Femr.example.com%2Foe%2Frun.php%3Fsite%3Dmy%2520clinic%26x%3D1';

        $delete = new MockApiFactory([new Response(200, [], '')]);
        $delete->api->unregisterRunner($url);
        self::assertSame('/api/OpenEmrRunner/v1/Register?' . $expected, $delete->requestTarget());

        $status = MockApiFactory::withJson(['registered' => false]);
        $status->api->runnerStatus($url);
        self::assertSame('/api/OpenEmrRunner/v1/Status?' . $expected, $status->requestTarget());
    }

    public function testStatusReadsTheAgreedFields(): void
    {
        $factory = MockApiFactory::withJson([
            'registered' => true,
            'lastPingAt' => '2026-12-10T15:04:05Z',
            'lastStatusCode' => 204,
            'lastError' => null,
            'consecutiveFailures' => 0,
            'paused' => false,
        ]);
        $status = $factory->api->runnerStatus(self::URL);
        self::assertSame('GET', $factory->request()->getMethod());
        self::assertSame('/api/OpenEmrRunner/v1/Status?runUrl=' . rawurlencode(self::URL), $factory->requestTarget());
        self::assertTrue($status['registered']);
        self::assertSame(204, $status['lastStatusCode']);
    }

    public function testStatus404IsAnApiExceptionWith404(): void
    {
        $factory = new MockApiFactory([new Response(404)]);
        try {
            $factory->api->runnerStatus(self::URL);
            self::fail('expected ClaimRevApiException');
        } catch (ClaimRevApiException $e) {
            self::assertSame(404, $e->httpStatusCode);
        }
    }
}
