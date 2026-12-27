<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\Modules\AtomExchange\AtomExchange;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Atom\Kernel\TestApplication;

/**
 * Who may use which channel, according to `authorization.peers`.
 */
final class AtomExchangePeersTest extends TestCase
{
    use TestApplication;

    public function testPeersFromTheConfigurationFileAreAppliedAtStart(): void
    {
        $exchange = $this->exchangeWithPeers(['node-b' => ['channels' => ['orders.*'], 'scopes' => ['exchange.send']], 7 => []]);

        self::assertTrue($exchange->isPeerAuthorized('node-b', 'orders.sync', 'exchange.send'));
        self::assertFalse($exchange->isPeerAuthorized('node-b', 'orders.sync', 'exchange.receive'));
        self::assertFalse($exchange->isPeerAuthorized('node-b', 'invoices'));
        self::assertTrue($exchange->isPeerAuthorized('7', 'invoices'));
        self::assertFalse($exchange->isPeerAuthorized('stranger', 'orders.sync'));
    }

    public function testEmptyListGivesNoAccess(): void
    {
        $exchange = new AtomExchange(['authorization' => ['peers' => ['node-b' => ['channels' => []], 'node-c' => ['scopes' => []]]]]);

        self::assertFalse($exchange->isPeerAuthorized('node-b', 'orders'));
        self::assertTrue($exchange->isPeerAuthorized('node-c', 'orders'));
        self::assertFalse($exchange->isPeerAuthorized('node-c', 'orders', 'exchange.send'));
        self::assertFalse($exchange->authorizePeer('node-d', [])->isPeerAuthorized('node-d', 'orders'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function wrongPeers(): iterable
    {
        yield 'text instead of peers' => ['node-b'];
        yield 'names without rules' => [['node-b']];
        yield 'text instead of channels' => [['node-b' => ['channels' => 'orders']]];
        yield 'text instead of scopes' => [['node-b' => ['scopes' => 'exchange.send']]];
        yield 'list in a list' => [['node-b' => ['channels' => [['orders']]]]];
        yield 'key that is not a text' => [['node-b' => ['publicKey' => ['ab']]]];
        yield 'too many peers' => [\array_fill(1, 1025, [])];
    }

    #[DataProvider('wrongPeers')]
    public function testWrongRuleStopsTheStart(mixed $peers): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->exchangeWithPeers($peers);
    }

    private function exchangeWithPeers(mixed $peers): AtomExchange
    {
        $app = $this->startApplication(null, ['exchange' => [
            'on' => true,
            'authorization' => ['strict' => true, 'peers' => $peers],
            'encryption' => ['sharedSecret' => \str_repeat('s', 40)],
        ]], ['AtomExchange']);
        $exchange = $app->modul->find(AtomExchange::class);
        self::assertInstanceOf(AtomExchange::class, $exchange);

        return $exchange;
    }
}
