<?php

declare(strict_types=1);

namespace Atom\Modules\KeyRotation;

use Atom\Atom;
use Atom\Config\Config;
use Atom\Config\Settings;
use Atom\HttpClient\HttpClient;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Modules\AtomExchange\AtomExchange;
use Atom\Modules\Contract\Module;
use Atom\Permission\PublicRoute;
use Atom\Security\AddressRule;
use Atom\Security\ReplayGuard;
use Atom\Terminal\Terminal;
use Closure;
use Override;

/**
 * Regular change of the keys with which applications of Atom connect to each other, so a key that leaked soon stops working.
 *
 * One application is the coordinator: from cron or the terminal (`keys:rotate`) it gives new keys to the applications from
 * `KEY_ROTATION_PEERS`, each application writes them to its own `.env`, and the connections are tested. The settings are in
 * `config/rotation.php`.
 */
final class KeyRotation extends Module
{
    private const int MESSAGES_PER_MINUTE = 120;

    private ?KeyRing $ring = null;

    #[Override]
    public function boot(Atom $app): void
    {
        $ring = $this->ring(Atom::$ROOT_DIR);
        $app->atpi->useSecrets(static fn(): array => $ring->accepted('ATPI_HMAC_SECRET'));
        $app->modul->find(AtomExchange::class)?->useSecrets(static fn(): array => $ring->accepted('EXCHANGE_SHARED_SECRET'));

        $settings = self::settings();
        if (!$settings['isCoordinator']) {
            $app->rateLimiter->limitPathSeparately($settings['path'], 'key-rotation', self::MESSAGES_PER_MINUTE, 60);
            $app->router->post($settings['path'], #[PublicRoute] fn(Request $request, Response $response): string
                => $this->receive($app, $settings['allowedIps'], $request, $response));
        }
    }

    #[Override]
    public function registerCommands(Terminal $terminal): Terminal
    {
        return new KeyRotationCommands($this)->register($terminal);
    }

    /**
     * Current keys for the code of the application, also for own variables listed in `KEY_ROTATION_KEYS`:
     * sign with `value('SHOP_API_SECRET')` and accept every key from `accepted('SHOP_API_SECRET')`.
     */
    public function ring(?string $root = null): KeyRing
    {
        return $this->ring ??= KeyRing::ofProject($root ?? Atom::$ROOT_DIR);
    }

    public function keys(string $root): RotationKeys
    {
        return new RotationKeys($root, $this->ring($root), self::settings()['names']);
    }

    /**
     * @param Closure(string): void $report
     */
    public function coordinator(string $root, Closure $report): RotationCoordinator
    {
        $settings = self::settings();
        $keys = $this->keys($root);
        $http = (isset(Atom::$app) ? Atom::$app->http : HttpClient::fromConfig([]))
            ->withoutRedirects()
            ->withoutRetry()
            ->timeout($settings['timeoutSeconds']);

        return new RotationCoordinator(
            root: $root,
            keys: $keys,
            messages: new RotationMessages($keys, new ReplayGuard()),
            memory: new RotationMemory($root),
            http: $settings['verifiesTls'] ? $http : $http->withoutTlsVerification(),
            path: $settings['path'],
            overlapSeconds: $settings['overlapSeconds'],
            report: $report,
        );
    }

    /**
     * @return array{isCoordinator: bool, names: list<string>, path: string, allowedIps: list<string>, intervalMinutes: int, overlapSeconds: int, timeoutSeconds: int, verifiesTls: bool}
     */
    public static function settings(): array
    {
        $config = Config::isLoaded('rotation') ? Config::get('rotation') : [];
        $settings = Settings::of($config);
        $list = static fn(mixed $value): array => \array_values(\array_filter(\array_map(\trim(...), \explode(',', Settings::text($value)))));

        return [
            'isCoordinator' => \strtolower($settings->string('role')) === 'coordinator',
            'names' => $list($config['keys'] ?? 'ATPI_HMAC_SECRET,EXCHANGE_SHARED_SECRET'),
            'path' => '/' . \trim($settings->string('path', '/_atom/keys'), '/'),
            'allowedIps' => $list($config['allowedIps'] ?? ''),
            'intervalMinutes' => \clamp($settings->int('intervalMinutes', 60), 5, 525_600),
            'overlapSeconds' => \clamp($settings->int('overlapSeconds', 10), 0, 60),
            'timeoutSeconds' => \clamp($settings->int('timeoutSeconds', 10), 1, 60),
            'verifiesTls' => $settings->bool('verifyTls', true),
        ];
    }

    /**
     * @param list<string> $allowedIps
     */
    private function receive(Atom $app, array $allowedIps, Request $request, Response $response): string
    {
        $ip = $request->getClientIp(trustProxy: true);
        $root = Atom::$ROOT_DIR;
        try {
            if ($allowedIps !== [] && !\array_any($allowedIps, static fn(string $rule): bool => AddressRule::matches($ip, $rule))) {
                throw new RotationException('The address is not in KEY_ROTATION_ALLOWED_IPS.');
            }
            $keys = $this->keys($root);
            $endpoint = new RotationEndpoint($keys, new RotationMessages($keys, ReplayGuard::shared('key-rotation')), new RotationMemory($root));
            $answer = $endpoint->answer($request->getRawBody());
            $response->setHeader('Content-Type', 'application/json');

            return $answer;
        } catch (RotationException $e) {
            // The sender is not known, so it is not told the reason.
            $app->log->warning('A message about changing keys was refused: ' . $e->getMessage(), ['ip' => $ip]);
            $response->statusCode(403);

            return 'Refused.';
        }
    }
}
