<?php

declare(strict_types=1);

namespace Tests\Atom\Security;

use Atom\Exception\NotFoundException;
use Atom\HttpFoundation\Request;
use Atom\Security\AddressGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AddressGateTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies('');
    }

    /**
     * @return iterable<string, array{bool, string, 2?: array<string, string>, 3?: string}>
     */
    public static function visitors(): iterable
    {
        yield 'the same computer' => [true, '127.0.0.1'];
        yield 'the same computer, IPv6' => [true, '::1'];
        yield 'internet' => [false, '203.0.113.5'];
        yield 'visitor pretending to be local' => [false, '203.0.113.5', ['X-Forwarded-For' => '127.0.0.1']];
        yield 'visitor behind a local proxy nobody configured' => [false, '127.0.0.1', ['X-Forwarded-For' => '203.0.113.5']];
        yield 'the same with another header' => [false, '127.0.0.1', ['X-Real-IP' => '203.0.113.5']];
        yield 'visitor behind a trusted proxy' => [false, '10.0.0.1', ['X-Forwarded-For' => '203.0.113.5']];
        yield 'allowed network behind a trusted proxy' => [true, '10.0.0.1', ['X-Forwarded-For' => '192.168.0.15'], '192.168.0.0/24'];
        yield 'nobody is allowed' => [false, '127.0.0.1', [], ''];
        yield 'unknown address' => [false, ''];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('visitors')]
    public function testOnlyChosenAddressesAreLetIn(bool $isAllowed, string $address, array $headers = [], string $rules = AddressGate::LOCAL_ONLY): void
    {
        Request::setTrustedProxies('10.0.0.1');
        $gate = new AddressGate($rules);
        $request = Request::fromRequest('GET', '/_atom/profiler', headers: $headers, serverParams: ['REMOTE_ADDR' => $address]);

        self::assertSame($isAllowed, $gate->allows($request));
        if (!$isAllowed) {
            $this->expectException(NotFoundException::class);
        }
        $gate->enforce($request);
    }
}
