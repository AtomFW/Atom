<?php

declare(strict_types=1);

namespace Tests\Atom\Modules\KeyRotation;

use Atom\Modules\AtomExchange\ExchangeCipher;
use Atom\Modules\KeyRotation\RotationException;
use Atom\Modules\KeyRotation\RotationKeys;
use Atom\Modules\KeyRotation\RotationMessages;
use Atom\Modules\KeyRotation\RotationPeer;
use Atom\Modules\KeyRotation\RotationStage;
use Atom\Security\ReplayGuard;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KeyRotationTest extends TestCase
{
    private RotationGroup $group;

    protected function setUp(): void
    {
        $this->group = new RotationGroup();
    }

    protected function tearDown(): void
    {
        $this->group->remove();
    }

    public function testAllApplicationsGetTheSameNewKeysAndForgetTheOldOnes(): void
    {
        $identities = \array_map(static fn(RotationKeys $keys): string => $keys->publicKey(), $this->group->keys);

        self::assertSame(RotationGroup::NAMES, $this->group->coordinator()->rotate());

        foreach (RotationGroup::NAMES as $name) {
            $accepted = $this->group->accepted($name);
            self::assertCount(1, $accepted['main']);
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $accepted['main'][0]);
            self::assertSame([$accepted['main'], $accepted['main'], $accepted['main']], \array_values($accepted));
        }
        foreach ($this->group->keys as $name => $keys) {
            self::assertNotSame($identities[$name], $keys->publicKey());
            self::assertSame(RotationStage::Idle, $keys->state()[1]);
        }
        self::assertSame($this->group->keys['shop']->publicKey(), $this->group->keys['main']->peers()['shop']->publicKey);
        self::assertStringStartsWith("APP_NAME=test # comment\n", (string) \file_get_contents($this->group->root('shop') . '/.env'));

        $previous = $this->group->ring('blog')->value('ATPI_HMAC_SECRET');
        $this->group->coordinator()->rotate();
        self::assertNotSame($previous, $this->group->ring('blog')->value('ATPI_HMAC_SECRET'));
        self::assertSame(
            ['shop' => ['ATPI_HMAC_SECRET' => true, 'EXCHANGE_SHARED_SECRET' => true], 'blog' => ['ATPI_HMAC_SECRET' => true, 'EXCHANGE_SHARED_SECRET' => true]],
            $this->group->coordinator()->test(),
        );
    }

    public function testNewKeysAreNotReadableInMessages(): void
    {
        $this->group->coordinator()->rotate();

        $sent = \implode("\n", $this->group->texts);
        foreach (RotationGroup::NAMES as $name) {
            self::assertStringNotContainsString($this->group->ring('main')->value($name), $sent);
        }
        self::assertStringNotContainsString($this->group->ring('main')->value(RotationKeys::IDENTITY), $sent);
        self::assertStringNotContainsString(
            $this->group->ring('main')->value('ATPI_HMAC_SECRET'),
            (string) \file_get_contents($this->group->root('main') . '/runtime/log/env_changes.log'),
        );
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function brokenSteps(): iterable
    {
        foreach (['hello', 'prepare', 'commit', 'test', 'finish'] as $step) {
            yield "{$step} does not come" => [$step, false];
            yield "answer to {$step} is lost" => [$step, true];
        }
    }

    #[DataProvider('brokenSteps')]
    public function testBrokenConnectionNeverSeparatesApplicationsAndTheNextRunRepairsEverything(string $step, bool $isDone): void
    {
        $this->group->coordinator()->rotate();
        $before = $this->group->ring('main')->value('ATPI_HMAC_SECRET');
        $this->group->breaks = static fn(string $name, string $current, bool $done): bool
            => $name === 'blog' && $current === $step && $done === $isDone;

        try {
            $this->group->coordinator()->rotate();
            self::fail('The change must not succeed.');
        } catch (RotationException $e) {
            self::assertStringContainsString('blog', $e->getMessage());
        }
        foreach (RotationGroup::NAMES as $name) {
            self::assertTrue($this->group->everybodyUnderstandsEverybody($name), $name);
        }
        if (\in_array($step, ['hello', 'prepare'], true)) {
            self::assertSame($before, $this->group->ring('main')->value('ATPI_HMAC_SECRET'));
            self::assertSame(RotationStage::Idle, $this->group->keys['main']->state()[1]);
        }

        $this->group->breaks = null;
        $this->group->coordinator()->rotate();
        foreach (RotationGroup::NAMES as $name) {
            $accepted = $this->group->accepted($name);
            self::assertSame([$accepted['main'], $accepted['main'], $accepted['main']], \array_values($accepted));
            self::assertCount(1, $accepted['main']);
        }
        self::assertNotContains($before, $this->group->accepted('ATPI_HMAC_SECRET')['blog']);
    }

    public function testPreviousKeysComeBackWhenTheTestShowsDifferentKeys(): void
    {
        $this->group->coordinator()->rotate();
        $before = $this->group->accepted('ATPI_HMAC_SECRET');
        $this->group->breaks = function (string $name, string $step, bool $isDone): bool {
            if ($name === 'blog' && $step === 'commit' && $isDone) {
                $this->group->keys['blog']->configure(static fn(): array => ['ATPI_HMAC_SECRET' => 'changed-by-hand']);
            }

            return false;
        };

        try {
            $this->group->coordinator()->rotate();
            self::fail('The change must not succeed.');
        } catch (RotationException $e) {
            self::assertStringContainsString('ATPI_HMAC_SECRET', $e->getMessage());
        }

        self::assertSame($before, $this->group->accepted('ATPI_HMAC_SECRET'));
        self::assertSame(RotationStage::Idle, $this->group->keys['blog']->state()[1]);
    }

    public function testApplicationThatCannotSaveItsFileStopsTheChange(): void
    {
        $file = $this->group->root('blog') . '/.env';
        \file_put_contents($file, "ATPI_HMAC_SECRET=second-definition\n", \FILE_APPEND);

        try {
            $this->group->coordinator()->rotate();
            self::fail('The change must not succeed.');
        } catch (RotationException $e) {
            self::assertStringContainsString('more than once', $e->getMessage());
            self::assertStringNotContainsString('second-definition', $e->getMessage());
        }
        self::assertSame(['old-atpi'], $this->group->ring('shop')->accepted('ATPI_HMAC_SECRET'));
        self::assertSame(['old-atpi'], $this->group->ring('main')->accepted('ATPI_HMAC_SECRET'));
    }

    public function testMemberGetsOnlyKeysThatItAllowsToChange(): void
    {
        $this->group->remove();
        $this->group = new RotationGroup(['shop' => ['ATPI_HMAC_SECRET']]);

        $this->group->coordinator()->rotate();

        self::assertSame($this->group->ring('main')->value('ATPI_HMAC_SECRET'), $this->group->ring('shop')->value('ATPI_HMAC_SECRET'));
        self::assertSame('old exchange', $this->group->ring('shop')->value('EXCHANGE_SHARED_SECRET'));
        self::assertNotSame('old exchange', $this->group->ring('main')->value('EXCHANGE_SHARED_SECRET'));
    }

    public function testOnlyKnownApplicationMayAskAndOnlyOnce(): void
    {
        $messages = fn(string $name): RotationMessages => new RotationMessages($this->group->keys[$name], new ReplayGuard());
        [$correct] = $messages('main')->write('shop', 'hello', '0123456789abcdef');
        $endpoint = $this->group->endpoint('shop');
        self::assertStringContainsString('signature', $endpoint->answer($correct));

        [$fromOtherMember] = $messages('blog')->write('shop', 'hello', '0123456789abcdef');
        [$forOther] = $messages('main')->write('blog', 'hello', '0123456789abcdef');
        $changed = \str_replace('hello', 'cancel', $messages('main')->write('shop', 'hello', '0123456789abcdef')[0]);
        foreach ([$correct, $fromOtherMember, $forOther, $changed, '', '[]', '{"message":"{}"}', '{"message":[],"signature":[]}'] as $text) {
            try {
                $endpoint->answer($text);
                self::fail('Accepted: ' . $text);
            } catch (RotationException) {
                self::assertSame(['old-atpi'], $this->group->ring('shop')->accepted('ATPI_HMAC_SECRET'));
            }
        }
    }

    public function testStolenOldIdentityIsRefusedAfterTheChange(): void
    {
        $stolen = $this->group->ring('main')->value(RotationKeys::IDENTITY);
        $this->group->coordinator()->rotate();

        $current = $this->group->ring('main')->value(RotationKeys::IDENTITY);
        $this->group->keys['main']->configure(static fn(): array => [RotationKeys::IDENTITY => $stolen]);
        [$text] = new RotationMessages($this->group->keys['main'], new ReplayGuard())->write('shop', 'hello', '0123456789abcdef');
        $this->group->keys['main']->configure(static fn(): array => [RotationKeys::IDENTITY => $current]);

        $this->expectException(RotationException::class);
        $this->group->endpoint('shop')->answer($text);
    }

    public function testKeysOfOtherUseAreRefused(): void
    {
        foreach (['UPDATER_SECRET_KEY', 'DB_PASSWORD', 'APP_DEBUG', 'CLUSTER_ENCRYPTION_KEY', 'KEY_ROTATION_PRIVATE_KEY', 'EXCHANGE_SIGNING_SECRET_KEY'] as $name) {
            try {
                new RotationKeys($this->group->root('main'), $this->group->ring('main'), [$name]);
                self::fail($name);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($name, $e->getMessage());
            }
        }
        self::assertSame(['SHOP_API_SECRET'], new RotationKeys($this->group->root('main'), $this->group->ring('main'), ['SHOP_API_SECRET'])->names);
    }

    public function testListOfApplicationsIsReadBackAndChecked(): void
    {
        $key = \str_repeat('ab', 32);
        $text = "shop|https://shop.test:8443/dir|{$key}+{$key},blog|http://192.168.0.5|{$key}";
        self::assertSame($text, RotationPeer::writeList(RotationPeer::parseList($text)));

        foreach (["shop|ftp://a|{$key}", "shop|https://a|abc", "sh op|https://a|{$key}", 'shop'] as $wrong) {
            try {
                RotationPeer::parseList($wrong);
                self::fail($wrong);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testExchangeUsesNewSecretsWithoutRestart(): void
    {
        $cipher = fn(string $name): ExchangeCipher => new ExchangeCipher('at-start')
            ->useSecrets(fn(): array => $this->group->ring($name)->accepted('EXCHANGE_SHARED_SECRET'));
        [$main, $shop] = [$cipher('main'), $cipher('shop')];
        $this->group->breaks = static fn(string $name, string $step): bool => $name === 'blog' && $step === 'finish';
        try {
            $this->group->coordinator()->rotate();
            self::fail('The change must not succeed.');
        } catch (RotationException) {
            $shopSecrets = $this->group->ring('shop')->accepted('EXCHANGE_SHARED_SECRET');
        }
        self::assertNotContains('old exchange', $shopSecrets);
        self::assertContains('old exchange', $this->group->ring('blog')->accepted('EXCHANGE_SHARED_SECRET'));
        self::assertSame(['id' => 1], $cipher('blog')->open($main->seal('main', 'blog', 'orders', ['id' => 1]))->payload);
        self::assertSame(['id' => 5], $cipher('blog')->open(new ExchangeCipher('old exchange')->seal('main', 'blog', 'orders', ['id' => 5]))->payload);

        $this->group->breaks = null;
        $this->group->coordinator()->rotate();
        self::assertSame(['id' => 2], $shop->open($main->seal('main', 'shop', 'orders', ['id' => 2]))->payload);
        self::assertSame('main', $shop->verifyAuthToken($main->issueAuthToken('main', 'shop'))['iss']);

        $this->expectExceptionMessage('authentication failed');
        $shop->open(new ExchangeCipher('old exchange')->seal('main', 'shop', 'orders', ['id' => 3]));
    }
}
