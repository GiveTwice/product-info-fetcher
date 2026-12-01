<?php

use GiveTwice\ProductInfoFetcher\Enum\FetchOutcome;
use GiveTwice\ProductInfoFetcher\HeadlessBrowser\Exceptions\BrowserException;
use GiveTwice\ProductInfoFetcher\HeadlessBrowser\HeadlessFetcher;
use GiveTwice\ProductInfoFetcher\HeadlessBrowser\HeadlessFetchResult;
use GiveTwice\ProductInfoFetcher\ProductInfoFetcher;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

it('classifies response outcomes without reporting wall metadata as a product', function ($status, $html, $outcome) {
    $history = [];
    $result = (new ProductInfoFetcher('https://example.com/product'))
        ->setClient(createMockClient($history, [new Response($status, [], $html)]))->fetchResult();

    expect($result->outcome)->toBe($outcome)
        ->and($result->httpStatus)->toBe($status)
        ->and($result->finalUrl)->toBe('https://example.com/product')
        ->and($result->hasProductData())->toBeFalse()
        ->and($history)->toHaveCount(1)
        ->and($result->attempts[0]->transport)->toBe('http');
})->with([
    [403, '<title>Access denied</title>', FetchOutcome::Blocked],
    [200, '<title>Robot Check</title>', FetchOutcome::Blocked],
    [200, '<form action="/errors/validateCaptcha">Enter the characters</form>', FetchOutcome::Blocked],
    [200, '<title>Before you continue</title>', FetchOutcome::Consent],
    [200, '<h1>Avant de continuer</h1>', FetchOutcome::Consent],
    [404, '<title>Recommended products</title>', FetchOutcome::Removed],
    [410, '', FetchOutcome::Removed],
    [200, '<h1>Pagina niet gevonden</h1>', FetchOutcome::Removed],
    [200, '<title>Page Not Found | Shop</title>', FetchOutcome::Removed],
    [500, '<title>Unavailable</title>', FetchOutcome::Error],
    [200, '<title>Welcome to our storefront</title>', FetchOutcome::Incomplete],
]);

it('reads product data behind consent without clicking through', function () {
    $result = (new ProductInfoFetcher)->setHtml('<h1>Voordat je verder gaat</h1>'.getFixture('JsonLd/complete-product.html'))->parse();

    expect($result->outcome)->toBe(FetchOutcome::Consent)
        ->and($result->hasProductData())->toBeTrue();
});

it('keeps a product named after a missing page', function () {
    $html = '<title>404 Page Not Found T-Shirt | Shop</title><script type="application/ld+json">{"@type":"Product","name":"404 Page Not Found T-Shirt","image":"https://shop.example/tee.jpg","offers":{"price":"19.99","priceCurrency":"EUR"}}</script>';

    expect((new ProductInfoFetcher)->setHtml($html)->parse()->outcome)->toBe(FetchOutcome::Success);
});

it('does not classify ordinary cookie notices and captcha library scripts as walls', function () {
    $result = (new ProductInfoFetcher)->setHtml('<footer>Cookies and privacy</footer><script src="recaptcha.js"></script>'.getFixture('JsonLd/complete-product.html'))->parse();
    expect($result->outcome)->toBe(FetchOutcome::Success);
});

it('reads only the text a visitor sees, however large the scripts', function (string $html, FetchOutcome $outcome) {
    expect((new ProductInfoFetcher)->setHtml($html)->parse()->outcome)->toBe($outcome);
})->with([
    'a block page behind a script of several megabytes' => [fn () => '<script>'.str_repeat('a<b;', 1_500_000).'</script><h1>Access denied</h1>', FetchOutcome::Blocked],
    'a script after a style closed with a space' => [fn () => '<style>p{}</style ><script>var error = "captcha";</script>'.getFixture('JsonLd/complete-product.html'), FetchOutcome::Success],
    'a script after a style that never closes' => [fn () => '<style>p{}<script>var error = "captcha";</script>'.getFixture('JsonLd/complete-product.html'), FetchOutcome::Success],
    'a block page with a script tag in a style comment' => [fn () => '<style>/* <script> */</style><h1>Access denied</h1><script src="app.js"></script>', FetchOutcome::Blocked],
    'a product page with a closing tag in a script attribute' => [fn () => '<script data-end="</script>">var error = "captcha";</script>'.getFixture('JsonLd/complete-product.html'), FetchOutcome::Success],
    'a product page with block words in a script' => [fn () => '<script>var error = "Access denied";</script>'.getFixture('JsonLd/complete-product.html'), FetchOutcome::Success],
]);

it('reads a page of deeply nested tags in well under a second', function () {
    $started = hrtime(true);
    $result = (new ProductInfoFetcher)->setHtml(str_repeat('<div>', 100_000).'<h1>Access denied</h1>')->parse();

    expect($result->outcome)->toBe(FetchOutcome::Blocked)
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(1.0);
});

it('retains both transports and only makes one optional browser attempt', function () {
    $browser = new class extends HeadlessFetcher
    {
        public int $calls = 0;

        public function fetch(string $url): HeadlessFetchResult
        {
            $this->calls++;

            return new HeadlessFetchResult(getFixture('JsonLd/complete-product.html'), 200, 'https://example.com/final', true, 'navigation_timeout');
        }
    };
    $history = [];
    $result = (new ProductInfoFetcher('https://example.com/product'))
        ->setClient(createMockClient($history, [new Response(403, [], 'Forbidden')]))
        ->setHeadlessFetcher($browser)->enableHeadlessFallback()->fetchResult();

    expect($result->outcome)->toBe(FetchOutcome::Success)
        ->and($result->attempts)->toHaveCount(2)
        ->and($result->attempts[0]->statusCode)->toBe(403)
        ->and($result->attempts[1]->transport)->toBe('browser')
        ->and($result->attempts[1]->timedOut)->toBeTrue()
        ->and($result->httpStatus)->toBe(200)
        ->and($result->finalUrl)->toBe('https://example.com/final')
        ->and($browser->calls)->toBe(1)->and($history)->toHaveCount(1);
});

it('captures connection errors without exposing credentials in diagnostic messages', function () {
    $history = [];
    $result = (new ProductInfoFetcher('https://example.com/product'))
        ->setClient(createMockClient($history, [new ConnectException('secret proxy password', new Request('GET', 'https://example.com'))]))->fetchResult();

    expect($result->outcome)->toBe(FetchOutcome::Error)
        ->and($result->httpStatus)->toBeNull()
        ->and(json_encode($result->toArray()))->not->toContain('secret proxy password');
});

it('captures the effective URL through redirects and retains one request chain', function () {
    $history = [];
    $result = (new ProductInfoFetcher('https://example.com/old'))
        ->setClient(createMockClient($history, [new Response(302, ['Location' => 'https://example.com/new']), new Response(200, [], getFixture('JsonLd/complete-product.html'))]))->fetchResult();
    expect($result->httpStatus)->toBe(200)->and($result->finalUrl)->toBe('https://example.com/new')->and($result->attempts)->toHaveCount(1);
});

it('reports a blocked browser response with both transport diagnostics', function () {
    $browser = new class extends HeadlessFetcher
    {
        public function fetch(string $url): HeadlessFetchResult
        {
            throw BrowserException::blocked('Forbidden', 403, '<title>Access denied</title>', [], 'https://example.com/challenge');
        }
    };
    $history = [];
    $result = (new ProductInfoFetcher('https://example.com/product'))
        ->setClient(createMockClient($history, [new Response(403, [], 'Forbidden')]))
        ->setHeadlessFetcher($browser)->enableHeadlessFallback()->fetchResult();

    expect($result->outcome)->toBe(FetchOutcome::Blocked)->and($result->name)->toBeNull()
        ->and($result->attempts)->toHaveCount(2)->and($result->attempts[0]->statusCode)->toBe(403)
        ->and($result->httpStatus)->toBe(403)->and($result->finalUrl)->toBe('https://example.com/challenge');
});
