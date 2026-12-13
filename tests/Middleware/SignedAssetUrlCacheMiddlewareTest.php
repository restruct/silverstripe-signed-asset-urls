<?php

namespace Restruct\SilverStripe\SignedAssetUrls\Tests\Middleware;

use Restruct\SilverStripe\SignedAssetUrls\Middleware\SignedAssetUrlCacheMiddleware;
use Restruct\SilverStripe\SignedAssetUrls\Services\AssetUrlSigningService;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\Middleware\HTTPCacheControlMiddleware;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;

/**
 * The middleware must cap a page's Cache-Control to the shortest-lived signed
 * URL it generated, so a cached page never outlives (and keeps serving) an
 * already-expired signed URL.
 */
class SignedAssetUrlCacheMiddlewareTest extends SapphireTest
{
    protected $usesDatabase = false;

    protected function setUp(): void
    {
        parent::setUp();
        Environment::setEnv('ASSET_SIGNING_SECRET', 'test-signing-secret-0123456789');
    }

    private function runMw(callable $delegate): HTTPResponse
    {
        return (new SignedAssetUrlCacheMiddleware())->process(new HTTPRequest('GET', '/'), $delegate);
    }

    private function maxAge(HTTPResponse $r): ?int
    {
        if (preg_match('/max-age=(\d+)/', (string) $r->getHeader('Cache-Control'), $m)) {
            return (int) $m[1];
        }
        return null;
    }

    private function svc(): AssetUrlSigningService
    {
        return Injector::inst()->get(AssetUrlSigningService::class);
    }

    public function testCapsMaxAgeToSignedUrlTtl(): void
    {
        $resp = $this->runMw(function () {
            $this->svc()->generateSignedURL('a/b.png', 60); // tracks expiry now+60
            $r = HTTPResponse::create('body');
            $r->addHeader('Cache-Control', 'public, max-age=86400');
            return $r;
        });
        $this->assertLessThanOrEqual(60, $this->maxAge($resp), 'long max-age capped to the 60s signed URL');
    }

    public function testNeverIncreasesAShorterMaxAge(): void
    {
        $resp = $this->runMw(function () {
            $this->svc()->generateSignedURL('a/b.png', 60);
            $r = HTTPResponse::create('body');
            $r->addHeader('Cache-Control', 'public, max-age=10');
            return $r;
        });
        $this->assertSame(10, $this->maxAge($resp), 'a shorter existing max-age is left alone');
    }

    public function testNoSignedUrlLeavesResponseUntouched(): void
    {
        $resp = $this->runMw(function () {
            $r = HTTPResponse::create('body');
            $r->addHeader('Cache-Control', 'public, max-age=86400');
            return $r;
        });
        $this->assertSame(86400, $this->maxAge($resp), 'no signed URL generated -> headers unchanged');
    }

    public function testSetsDefaultWhenNoCacheControl(): void
    {
        # Issue #8 changed this on purpose: with no header yet, the middleware no longer writes
        # "private, max-age=N" itself (that replaced core's no-store) but steers core's state, so
        # the default now shows once core has applied it - here core's live default (enabled).
        $resp = $this->runWithCore(function () {
            $this->svc()->generateSignedURL('a/b.png', 60);
            return HTTPResponse::create('body');
        }, HTTPCacheControlMiddleware::STATE_ENABLED);
        $this->assertNotNull($this->maxAge($resp), 'a default Cache-Control is set');
        $this->assertLessThanOrEqual(60, $this->maxAge($resp));
        $this->assertStringContainsString('private', (string) $resp->getHeader('Cache-Control'));
    }

    /**
     * The released (1.2.1) default, for a stack without HTTPCacheControlMiddleware: nobody else
     * writes the header, so the middleware does - "private, max-age=N" and an Expires.
     */
    public function testSetsDefaultWhenNoCacheControlAndCoreIsNotInTheStack(): void
    {
        # Director's stack without core's cache middleware (the Injector is nested per test).
        $director = Injector::inst()->get(Director::class);
        $director->setMiddlewares(array_filter(
            $director->getMiddlewares(),
            fn ($middleware) => !$middleware instanceof HTTPCacheControlMiddleware
        ));
        # Core's live default state (enabled, no forcing). The test environment is "dev", whose
        # default state is disabled; since #12 the fallback respects a disabled state (see
        # testKeepsNoStoreOfAPageThatDisabledCachingWhenCoreIsNotInTheStack).
        Config::modify()->set(HTTPCacheControlMiddleware::class, 'defaultState', HTTPCacheControlMiddleware::STATE_ENABLED);
        Config::modify()->set(HTTPCacheControlMiddleware::class, 'defaultForcingLevel', 0);
        HTTPCacheControlMiddleware::reset();

        $resp = $this->runMw(function () {
            $this->svc()->generateSignedURL('a/b.png', 60);
            return HTTPResponse::create('body');
        });
        $this->assertNotNull($this->maxAge($resp), 'a default Cache-Control is set');
        $this->assertLessThanOrEqual(60, $this->maxAge($resp));
        $this->assertStringStartsWith('private', (string) $resp->getHeader('Cache-Control'));
        $this->assertNotNull($resp->getHeader('Expires'));
    }

    /**
     * Issue #12: without HTTPCacheControlMiddleware in Director's stack, the 1.2.1 fallback above
     * still applies, but a page that called disableCache() asked for no-store. The core singleton
     * holds that state even when core's middleware never writes it; making the page cacheable for
     * the signed URL's lifetime contradicted it.
     */
    public function testKeepsNoStoreOfAPageThatDisabledCachingWhenCoreIsNotInTheStack(): void
    {
        $director = Injector::inst()->get(Director::class);
        $director->setMiddlewares(array_filter(
            $director->getMiddlewares(),
            fn ($middleware) => !$middleware instanceof HTTPCacheControlMiddleware
        ));
        HTTPCacheControlMiddleware::reset();

        $resp = $this->runMw(function () {
            $this->svc()->generateSignedURL('a/b.png', 60);
            HTTPCacheControlMiddleware::singleton()->disableCache(true);
            return HTTPResponse::create('body');
        });

        $this->assertStringContainsString('no-store', (string) $resp->getHeader('Cache-Control'), 'a page that asked for no-store keeps it');
        $this->assertNull($this->maxAge($resp), 'and is not made cacheable for the signed URL\'s lifetime');
        $this->assertNull($resp->getHeader('Expires'), 'nor given an Expires in the future');
    }

    /**
     * Issue #8, as a real request meets it: this middleware is registered after framework's, so it
     * runs outside HTTPCacheControlMiddleware and finds the header core already wrote.
     */
    public function testLeavesANoStoreHeaderAlone(): void
    {
        $resp = $this->runMw(function () {
            $this->svc()->generateSignedURL('a/b.png', 60);
            $r = HTTPResponse::create('body');
            $r->addHeader('Cache-Control', 'no-cache, no-store, must-revalidate');
            return $r;
        });
        $this->assertSame('no-cache, no-store, must-revalidate', $resp->getHeader('Cache-Control'));
        $this->assertNull($resp->getHeader('Expires'), 'no Expires in the future on a no-store page');
    }

    /**
     * Issue #8, when HTTPCacheControlMiddleware runs outside this middleware (a project that
     * reordered Director.Middlewares): core then only fills a Cache-Control header that is still
     * empty. Run this middleware, then apply core's state the way core does after it, with core in
     * the given default state (a fresh singleton per call).
     */
    private function runWithCore(callable $delegate, string $defaultState, int $defaultForcingLevel = 0): HTTPResponse
    {
        Config::modify()->set(HTTPCacheControlMiddleware::class, 'defaultState', $defaultState);
        Config::modify()->set(HTTPCacheControlMiddleware::class, 'defaultForcingLevel', $defaultForcingLevel);
        HTTPCacheControlMiddleware::reset();

        $response = $this->runMw($delegate);
        HTTPCacheControlMiddleware::singleton()->applyToResponse($response);

        return $response;
    }

    public function testKeepsNoStoreOfAPageThatDisabledCaching(): void
    {
        # Live defaults (state enabled, no forcing); the page calls disableCache() itself, as a
        # form with a security token does.
        $resp = $this->runWithCore(function () {
            $this->svc()->generateSignedURL('a/b.png', 60);
            HTTPCacheControlMiddleware::singleton()->disableCache();
            return HTTPResponse::create('body');
        }, HTTPCacheControlMiddleware::STATE_ENABLED);

        $header = (string) $resp->getHeader('Cache-Control');
        $this->assertStringContainsString('no-store', $header, 'a page that asked for no-store keeps it');
        $this->assertNull($this->maxAge($resp), 'and is not made cacheable for the signed URL\'s lifetime');
        $this->assertNull($resp->getHeader('Expires'), 'nor given an Expires in the future');
    }

    public function testKeepsNoStoreOfTheDevEnvironmentDefault(): void
    {
        # Framework's dev-environment config: disabled, at forcing level 3.
        $resp = $this->runWithCore(function () {
            $this->svc()->generateSignedURL('a/b.png', 60);
            return HTTPResponse::create('body');
        }, HTTPCacheControlMiddleware::STATE_DISABLED, 3);

        $this->assertStringContainsString('no-store', (string) $resp->getHeader('Cache-Control'));
        $this->assertNull($this->maxAge($resp));
    }

    public function testCapsTheMaxAgeOfACacheablePageThroughCoresState(): void
    {
        # A page that asked to be public for a day: private now (as before #8), and no longer
        # than the signed URL lives.
        $resp = $this->runWithCore(function () {
            $this->svc()->generateSignedURL('a/b.png', 60);
            HTTPCacheControlMiddleware::singleton()->publicCache(false, 86400);
            return HTTPResponse::create('body');
        }, HTTPCacheControlMiddleware::STATE_ENABLED);

        $header = (string) $resp->getHeader('Cache-Control');
        $this->assertStringContainsString('private', $header);
        $this->assertStringNotContainsString('public', $header);
        $this->assertLessThanOrEqual(60, $this->maxAge($resp));
        $this->assertGreaterThanOrEqual(55, $this->maxAge($resp));
        $this->assertNotNull($resp->getHeader('Expires'), 'core writes Expires from the capped max-age');
    }

    public function testNeverIncreasesAShorterMaxAgeInCoresState(): void
    {
        $resp = $this->runWithCore(function () {
            $this->svc()->generateSignedURL('a/b.png', 60);
            HTTPCacheControlMiddleware::singleton()->publicCache(false, 10);
            return HTTPResponse::create('body');
        }, HTTPCacheControlMiddleware::STATE_ENABLED);

        $this->assertSame(10, $this->maxAge($resp), 'a shorter max-age in core\'s state is left alone');
    }

    public function testKeepsAShorterMaxAgeSetOnASingleState(): void
    {
        # setStateDirective() sets a directive on one state only. Switching that page from public
        # to private must carry its shorter max-age along, not end private without any.
        $resp = $this->runWithCore(function () {
            $this->svc()->generateSignedURL('a/b.png', 60);
            HTTPCacheControlMiddleware::singleton()
                ->publicCache()
                ->setStateDirective(HTTPCacheControlMiddleware::STATE_PUBLIC, 'max-age', 10);
            return HTTPResponse::create('body');
        }, HTTPCacheControlMiddleware::STATE_ENABLED);

        $this->assertStringContainsString('private', (string) $resp->getHeader('Cache-Control'));
        $this->assertSame(10, $this->maxAge($resp), 'the page\'s shorter max-age survives the switch to private');
    }
}
