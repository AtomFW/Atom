<?php

declare(strict_types=1);

namespace Atom\Modules\AtomExchange;

use Atom\Async\Async;
use Atom\Atom;
use Atom\Cache\Contract\RedisAdapterInterface;
use Atom\Cache\InMemoryRedisAdapter;
use Atom\Cache\RespRedisAdapter;
use Atom\Config\Settings;
use Atom\Exception\ForbiddenException;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Modules\Contract\AtomModuleInterface;
use Atom\Permission\PublicRoute;
use Atom\Security\ReplayGuard;
use Atom\Terminal\Terminal;
use Closure;
use Generator;
use InvalidArgumentException;
use Io\Poll\Context as PollContext;
use Io\Poll\Event as PollEvent;
use Override;
use Random\Engine\Secure;
use Random\Randomizer;
use RuntimeException;
use SensitiveParameter;
use StreamPollHandle;
use Throwable;
use Time\Duration;
use Uri\Rfc3986\Uri;

/**
 * Official `AtomExchange` module (`Atom\Modules\AtomExchange`) enabling ultra-fast,
 * AEAD-encrypted, Ed25519-authenticated, ACL-authorized, checksum-validated, and
 * on-the-fly compressed data exchange between Atom nodes over Redis, multiplexed
 * PHP 8.6 `\Io\Poll\Context` streams, or stateless HTTP endpoints.
 */
final class AtomExchange implements AtomModuleInterface
{
    public const string VERSION = '1.1.0';

    private const int MAX_PEERS = 1024;
    public const string HEADER_CHECKSUM = 'X-Atom-Exchange-Checksum';
    public const string HEADER_NODE_ID = 'X-Atom-Node-Id';
    public const string HEADER_AUTH_TOKEN = 'X-Atom-Exchange-Token';

    /** @var array<string, mixed> */
    private array $options;

    private string $localNodeId;
    private ExchangeCipher $cipher;
    private ?RedisAdapterInterface $redisAdapter = null;
    private bool $strictAuthorization = false;
    private bool $enforceRecipientMatch = false;

    /**
     * Bounded peer ACL authorization registry (`nodeId => ExchangePeerRule`).
     *
     * @var array<string, ExchangePeerRule>
     */
    private array $peerRules = [];

    /**
     * Bounded channel handler registry (`channel => callable(ExchangePacket): mixed`).
     *
     * @var array<string, callable(ExchangePacket): mixed>
     */
    private array $channelHandlers = [];

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        #[SensitiveParameter]
        array $options = [],
        ?RedisAdapterInterface $redisAdapter = null,
    ) {
        $this->options = $options;
        $this->localNodeId = Settings::of($options)->string('nodeId', 'atom-node-local');

        $authCfg = \is_array($options['authorization'] ?? null) ? $options['authorization'] : [];
        $this->strictAuthorization = (bool) ($authCfg['strict'] ?? false);
        $this->enforceRecipientMatch = (bool) ($authCfg['enforceRecipientMatch'] ?? false);

        $this->cipher = $this->buildCipherFromOptions($options);
        $this->redisAdapter = $redisAdapter;

        $this->authorizeConfiguredPeers($authCfg['peers'] ?? []);
    }

    /**
     * @param mixed $peers Name of a node => its rule, from "authorization.peers"
     * @throws InvalidArgumentException When there are too many rules or one is written wrongly, so a mistake never gives access to everything
     */
    private function authorizeConfiguredPeers(#[SensitiveParameter] mixed $peers): void
    {
        if (!\is_array($peers)) {
            throw new InvalidArgumentException('The setting "authorization.peers" of AtomExchange must be a list of nodes with their rules.');
        }
        if (\count($peers) > self::MAX_PEERS) {
            throw new InvalidArgumentException('AtomExchange takes rules for at most ' . self::MAX_PEERS . ' nodes.');
        }

        foreach ($peers as $node => $rule) {
            if (!\is_array($rule)) {
                throw new InvalidArgumentException("The rule of the node \"{$node}\" of AtomExchange must be an array with \"channels\", \"scopes\" and \"publicKey\".");
            }
            $lists = [];
            foreach (['channels', 'scopes'] as $name) {
                $list = $rule[$name] ?? ['*'];
                $lists[$name] = \is_array($list)
                    ? Settings::texts($list)
                    : throw new InvalidArgumentException("The setting \"{$name}\" of the node \"{$node}\" of AtomExchange must be a list, for example ['orders'].");
            }
            $key = $rule['publicKey'] ?? '';
            if (!\is_string($key)) {
                throw new InvalidArgumentException("The setting \"publicKey\" of the node \"{$node}\" of AtomExchange must be a text.");
            }
            $this->authorizePeer((string) $node, $lists['channels'], $key !== '' ? $key : null, $lists['scopes']);
        }
    }

    #[Override]
    public function getName(): string
    {
        return 'AtomExchange';
    }

    #[Override]
    public function getVersion(): string
    {
        return self::VERSION;
    }

    #[Override]
    public function dependencies(): array
    {
        return [];
    }

    public function cipher(): ExchangeCipher
    {
        return $this->cipher;
    }

    public function getLocalNodeId(): string
    {
        return $this->localNodeId;
    }

    public function withSharedSecret(#[SensitiveParameter] string $secret, string $keyId = 'atmx-k1'): self
    {
        $nextOpts = $this->options;
        $nextOpts['encryption'] = [
            ...(\is_array($this->options['encryption'] ?? null) ? $this->options['encryption'] : []),
            'on' => true,
            'sharedSecret' => $secret,
            'keyId' => $keyId,
        ];

        $clone = new self($nextOpts, $this->redisAdapter);
        $clone->channelHandlers = $this->channelHandlers;
        $clone->peerRules = $this->peerRules;
        $clone->strictAuthorization = $this->strictAuthorization;
        $clone->enforceRecipientMatch = $this->enforceRecipientMatch;

        return $clone;
    }

    /**
     * Takes the shared secret from this function every time, so it may change while the process works.
     *
     * @param Closure(): list<string> $secrets The current secret, then others that are still accepted
     */
    public function useSecrets(Closure $secrets): void
    {
        $this->cipher->useSecrets($secrets);
    }

    public function setRedisAdapter(?RedisAdapterInterface $adapter): void
    {
        $this->redisAdapter = $adapter;
    }

    /**
     * Enables or disables strict zero-trust peer ACL enforcement (when `true`, unknown peers are rejected).
     */
    public function setStrictAuthorization(bool $strict = true, bool $enforceRecipientMatch = false): self
    {
        $this->strictAuthorization = $strict;
        $this->enforceRecipientMatch = $enforceRecipientMatch;
        return $this;
    }

    /**
     * Authorizes a remote Atom node for specific channels & capability scopes, optionally pinning its Ed25519 public key.
     *
     * @param list<string> $allowedChannels An empty list gives access to no channel
     * @param list<string> $scopes An empty list gives no scope
     */
    public function authorizePeer(
        string $nodeId,
        array $allowedChannels = ['*'],
        ?string $signingPublicKeyHex = null,
        array $scopes = ['*'],
    ): self {
        $cleanNode = \trim($nodeId);
        if ($cleanNode === '') {
            return $this;
        }

        if (\count($this->peerRules) >= self::MAX_PEERS && !isset($this->peerRules[$cleanNode])) {
            unset($this->peerRules[\array_key_first($this->peerRules)]);
        }

        $this->peerRules[$cleanNode] = new ExchangePeerRule(
            nodeId: $cleanNode,
            allowedChannels: $allowedChannels,
            signingPublicKeyHex: $signingPublicKeyHex,
            scopes: $scopes,
        );

        if ($signingPublicKeyHex !== null && \trim($signingPublicKeyHex) !== '') {
            $this->cipher->registerPeerPublicKey($cleanNode, $signingPublicKeyHex);
        }

        return $this;
    }

    public function revokePeer(string $nodeId): self
    {
        unset($this->peerRules[\trim($nodeId)]);
        return $this;
    }

    public function isPeerAuthorized(string $nodeId, string $channel, ?string $requiredScope = null): bool
    {
        $rule = $this->peerRules[$nodeId] ?? null;
        if ($rule === null) {
            return !$this->strictAuthorization;
        }

        if (!$rule->allowsChannel($channel)) {
            return false;
        }

        if ($requiredScope !== null && $requiredScope !== '' && !$rule->hasScope($requiredScope)) {
            return false;
        }

        return true;
    }

    /**
     * Computes a deterministic checksum (`sha256`, `xxh128`, `crc32c`, `xxh3`).
     */
    public function computeChecksum(string $data, string $algo = 'sha256'): string
    {
        return ExchangeCipher::computeChecksum($data, $algo);
    }

    /**
     * Constant-time checksum verification (`\hash_equals()`).
     */
    public function verifyChecksum(string $data, string $expectedChecksum, string $algo = 'sha256'): bool
    {
        return ExchangeCipher::verifyChecksum($data, $expectedChecksum, $algo);
    }

    /**
     * Compresses raw data on the fly (`deflate`, `gzip`, `zlib`).
     */
    public function compressOnTheFly(string $raw, string $codec = 'deflate', int $level = 3): string
    {
        return ExchangeCipher::compressData($raw, $codec, $level);
    }

    /**
     * Decompresses on-the-fly compressed data with expansion-ratio bomb protection.
     */
    public function decompressOnTheFly(string $compressed, string $codec = 'deflate', int $maxBytes = 4_194_304): string
    {
        return ExchangeCipher::decompressData($compressed, $codec, $maxBytes);
    }

    /**
     * Streams on-the-fly chunk compression (`O(1)` memory `Generator`).
     *
     * @param iterable<int, string> $chunks
     * @return Generator<int, string>
     */
    public function streamCompress(iterable $chunks, string $codec = 'deflate', int $level = 3): Generator
    {
        yield from ExchangeCipher::streamCompress($chunks, $codec, $level);
    }

    /**
     * Streams on-the-fly chunk decompression (`O(1)` memory `Generator`).
     *
     * @param iterable<int, string> $chunks
     * @return Generator<int, string>
     */
    public function streamDecompress(iterable $chunks, string $codec = 'deflate', int $maxOutputBytes = 16_777_216): Generator
    {
        yield from ExchangeCipher::streamDecompress($chunks, $codec, $maxOutputBytes);
    }

    /**
     * Issues a signed, time-bounded authorization token for peer-to-peer HTTP/SSE/ATPI requests.
     *
     * @param list<string> $scopes
     */
    public function createPeerAuthToken(
        string $targetNodeId = '*',
        array $scopes = ['*'],
        ?Duration $ttl = null,
    ): string {
        return $this->cipher->issueAuthToken($this->localNodeId, $targetNodeId, $scopes, $ttl);
    }

    /**
     * Verifies a peer authorization token against this node's cryptographic key and required scope.
     *
     * @return array<string, mixed>
     */
    public function verifyPeerAuthToken(
        string $token,
        ?string $requiredScope = null,
    ): array {
        return $this->cipher->verifyAuthToken($token, $this->localNodeId, $requiredScope);
    }

    #[Override]
    public function boot(Atom $app): void
    {
        $cfg = $app->config->get('exchange');
        if (empty($cfg['on'])) {
            return;
        }

        $merged = Settings::of(\array_replace_recursive($cfg, $this->options))->all();
        if (Settings::of($merged)->section('encryption')->string('sharedSecret') !== '') {
            $this->cipher = $this->buildCipherFromOptions($merged);
        }

        $authCfg = \is_array($merged['authorization'] ?? null) ? $merged['authorization'] : [];
        $this->strictAuthorization = (bool) ($authCfg['strict'] ?? $this->strictAuthorization);
        $this->enforceRecipientMatch = (bool) ($authCfg['enforceRecipientMatch'] ?? $this->enforceRecipientMatch);
        // Rules given to the constructor come after these from the file, and replace the whole rule of the same node.
        $this->authorizeConfiguredPeers(Settings::of($cfg)->section('authorization')->all()['peers'] ?? []);
        $this->authorizeConfiguredPeers(Settings::of($this->options)->section('authorization')->all()['peers'] ?? []);

        $driver = Settings::of($cfg)->section('driver');
        $driverName = $driver->string('driver');
        if ($this->redisAdapter === null && $driverName === 'redis') {
            $this->redisAdapter = new RespRedisAdapter($driver->all());
        } elseif ($this->redisAdapter === null && $driverName === 'memory') {
            $this->redisAdapter = new InMemoryRedisAdapter(true);
        }

        $endpointCfg = \is_array($cfg['endpoint'] ?? null) ? $cfg['endpoint'] : [];
        if (!empty($endpointCfg['on'])) {
            $path = Settings::of($endpointCfg)->string('path', '/_atom/exchange');
            $app->router->post($path, #[PublicRoute] function (Request $req, Response $res): string {
                $res->setHeader('Content-Type', 'application/octet-stream');
                try {
                    $rawBody = \trim($req->getRawBody());
                    $wireChecksum = $req->getHeader(self::HEADER_CHECKSUM);
                    if (\is_string($wireChecksum) && \trim($wireChecksum) !== '') {
                        if (!ExchangeCipher::verifyChecksum($rawBody, $wireChecksum, 'sha256')) {
                            $res->statusCode(400);
                            return 'Wire frame SHA-256 checksum mismatch.';
                        }
                    }

                    $replyFrame = $this->handleWireRequest($rawBody);
                    $res->setHeader(self::HEADER_CHECKSUM, ExchangeCipher::computeChecksum($replyFrame, 'sha256'));
                    $res->setHeader(self::HEADER_NODE_ID, $this->localNodeId);
                    return $replyFrame;
                } catch (ForbiddenException $e) {
                    $res->statusCode(403);
                    return $e->getMessage();
                } catch (Throwable $e) {
                    $res->statusCode(400);
                    return $e->getMessage();
                }
            });
        }
    }

    /**
     * Registers a stateless handler for an incoming encrypted exchange channel.
     *
     * @param callable(ExchangePacket): mixed $handler
     */
    public function onChannel(string $channel, callable $handler): self
    {
        if (\count($this->channelHandlers) >= 256 && !isset($this->channelHandlers[$channel])) {
            $oldest = \array_key_first($this->channelHandlers);
            unset($this->channelHandlers[$oldest]);
        }

        $this->channelHandlers[$channel] = $handler;
        return $this;
    }

    /**
     * Seals a payload for `$recipientNodeId` into an encrypted, checksummed, optionally compressed wire frame.
     *
     * @param list<string> $scopes
     */
    public function sealFrame(
        string $recipientNodeId,
        string $channel,
        mixed $payload,
        bool $binaryOutput = false,
        ?bool $forceCompress = null,
        ?string $codecOverride = null,
        array $scopes = [],
    ): string {
        return $this->cipher->seal(
            senderNodeId: $this->localNodeId,
            recipientNodeId: $recipientNodeId,
            channel: $channel,
            payload: $payload,
            binaryOutput: $binaryOutput,
            forceCompress: $forceCompress,
            codecOverride: $codecOverride,
            scopes: $scopes,
        );
    }

    /**
     * Opens, verifies AEAD/Ed25519 authenticity & dual checksums, and enforces peer/channel ACL authorization.
     */
    public function openFrame(
        string $wireFrame,
        bool $isBinaryInput = false,
        ?string $requiredScope = null,
    ): ExchangePacket {
        $packet = $this->cipher->open($wireFrame, $isBinaryInput);
        $this->assertPacketAuthorized($packet, $requiredScope);

        return $packet;
    }

    /**
     * Processes an incoming encrypted wire frame, enforces peer authorization, invokes the registered channel callback,
     * and returns an encrypted, checksummed reply wire frame back to the sender.
     */
    public function handleWireRequest(string $wireFrame, ?string $requiredScope = null): string
    {
        $packet = $this->openFrame(\trim($wireFrame), false, $requiredScope);
        $handler = $this->channelHandlers[$packet->channel] ?? null;

        $responsePayload = $handler !== null
            ? $handler($packet)
            : ['ok' => true, 'ack' => $packet->packetId];

        return $this->cipher->seal(
            senderNodeId: $this->localNodeId,
            recipientNodeId: $packet->senderNodeId,
            channel: $packet->channel . ':reply',
            payload: $responsePayload,
            binaryOutput: false,
        );
    }

    /**
     * Pushes an encrypted packet to `$recipientNodeId`'s ultra-fast Redis inbox & pub/sub channel.
     */
    public function sendViaRedis(
        string $recipientNodeId,
        string $channel,
        mixed $payload,
        int $maxInboxSize = 2048,
        ?bool $forceCompress = null,
    ): string {
        if ($this->redisAdapter === null || !$this->redisAdapter->isAvailable()) {
            throw new RuntimeException('Redis adapter is not available for AtomExchange.');
        }

        $frame = $this->sealFrame($recipientNodeId, $channel, $payload, false, $forceCompress);
        $inboxKey = 'inbox:' . $recipientNodeId;
        $this->redisAdapter->rPush($inboxKey, $frame, \clamp($maxInboxSize, 16, 100_000));
        $this->redisAdapter->publish('pub:' . $recipientNodeId . ':' . $channel, $frame);

        return $frame;
    }

    /**
     * Broadcasts an encrypted payload across multiple Atom nodes via Redis in one call.
     *
     * @param list<string> $recipientNodeIds
     * @return array<string, string> Map of `recipientNodeId => wireFrame`
     */
    public function broadcastViaRedis(
        array $recipientNodeIds,
        string $channel,
        mixed $payload,
        int $maxInboxSize = 2048,
    ): array {
        $frames = [];
        foreach ($recipientNodeIds as $peerId) {
            $clean = \trim($peerId);
            if ($clean === '' || $clean === $this->localNodeId) {
                continue;
            }
            $frames[$clean] = $this->sendViaRedis($clean, $channel, $payload, $maxInboxSize);
        }

        return $frames;
    }

    /**
     * Drains up to `$limit` encrypted packets from this node's Redis inbox and decrypts + authorizes them.
     *
     * @return list<ExchangePacket>
     */
    public function receiveFromRedis(int $limit = 32, ?string $nodeIdOverride = null): array
    {
        if ($this->redisAdapter === null || !$this->redisAdapter->isAvailable()) {
            return [];
        }

        $targetNode = $nodeIdOverride ?? $this->localNodeId;
        $inboxKey = 'inbox:' . $targetNode;
        $max = \clamp($limit, 1, 1024);
        $packets = [];

        for ($i = 0; $i < $max; $i++) {
            $rawFrame = $this->redisAdapter->lPop($inboxKey);
            if ($rawFrame === null || $rawFrame === '') {
                break;
            }
            $packets[] = $this->openFrame($rawFrame, false);
        }

        return $packets;
    }

    /**
     * Sends an encrypted, checksummed request frame to a remote Atom HTTP endpoint (`/_atom/exchange`)
     * using RFC 3986 URI validation and strict `\Time\Duration` timeout, then opens & verifies the encrypted reply.
     */
    public function sendViaHttp(
        string $endpointUrl,
        string $recipientNodeId,
        string $channel,
        mixed $payload,
        ?Duration $timeout = null,
        ?bool $forceCompress = null,
    ): ExchangePacket {
        $parsedUri = Uri::parse(\trim($endpointUrl));
        $scheme = $parsedUri !== null ? \strtolower((string) $parsedUri->getScheme()) : '';
        if ($parsedUri === null || ($scheme !== 'http' && $scheme !== 'https')) {
            throw new RuntimeException('Invalid HTTP/HTTPS endpoint URL supplied to AtomExchange::sendViaHttp().');
        }

        $wireFrame = $this->sealFrame($recipientNodeId, $channel, $payload, false, $forceCompress);
        $wireChecksum = ExchangeCipher::computeChecksum($wireFrame, 'sha256');
        $authToken = $this->createPeerAuthToken($recipientNodeId, ['exchange.send']);
        $timeoutSec = \max(0.2, ($timeout ?? Duration::fromMilliseconds(1500))->seconds + (($timeout->nanoseconds ?? 0) / 1_000_000_000));

        $context = \stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => \implode("\r\n", [
                    'Content-Type: application/octet-stream',
                    self::HEADER_NODE_ID . ': ' . $this->localNodeId,
                    self::HEADER_CHECKSUM . ': ' . $wireChecksum,
                    self::HEADER_AUTH_TOKEN . ': ' . $authToken,
                ]),
                'content' => $wireFrame,
                'timeout' => $timeoutSec,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $fh = \fopen($endpointUrl, 'rb', false, $context);
        if ($fh === false) {
            throw new RuntimeException("Failed to connect to remote AtomExchange HTTP endpoint '{$endpointUrl}'.");
        }

        try {
            $replyRaw = \stream_get_contents($fh);
        } finally {
            \fclose($fh);
        }

        if (!\is_string($replyRaw) || \trim($replyRaw) === '') {
            throw new RuntimeException('Empty reply received from remote AtomExchange HTTP endpoint.');
        }

        return $this->openFrame(\trim($replyRaw), false);
    }

    /**
     * Multiplexes encrypted frames in parallel across multiple non-blocking stream/socket peers
     * using PHP 8.6 native `\Io\Poll\Context` (zero `stream_select()` overhead). Streams of Swoole / OpenSwoole do not work
     * with it, so there every peer is served by its own coroutine.
     *
     * @param array<string, resource> $peerStreams Map of `recipientNodeId => connected stream`
     * @return array<string, ExchangePacket> Decrypted replies indexed by `recipientNodeId`
     */
    public function exchangeOverStreams(
        array $peerStreams,
        string $channel,
        mixed $payload,
        ?Duration $timeout = null,
    ): array {
        if ($peerStreams === []) {
            return [];
        }

        $waitTimeout = $timeout ?? Duration::fromMilliseconds(1000);
        if (Async::isInSwooleCoroutine()) {
            return $this->exchangeInCoroutines($peerStreams, $channel, $payload, $waitTimeout);
        }

        $poll = new PollContext();

        /** @var array<string, array{stream: resource, watcher: \Io\Poll\Watcher, writeBuf: string, readBuf: string, done: bool}> $states */
        $states = [];
        $replies = [];

        try {
            foreach ($peerStreams as $peerId => $stream) {
                if (!\is_resource($stream)) {
                    continue;
                }
                \stream_set_blocking($stream, false);
                $frame = $this->sealFrame($peerId, $channel, $payload, false) . "\n";
                $watcher = $poll->add(new StreamPollHandle($stream), [PollEvent::Write], $peerId);
                $states[$peerId] = [
                    'stream' => $stream,
                    'watcher' => $watcher,
                    'writeBuf' => $frame,
                    'readBuf' => '',
                    'done' => false,
                ];
            }

            $pending = \count($states);
            $maxLoops = 256;
            $loops = 0;

            while ($pending > 0 && $loops < $maxLoops) {
                $loops++;
                $triggered = $poll->wait($waitTimeout);
                if ($triggered === []) {
                    break;
                }

                foreach ($triggered as $watcher) {
                    $data = $watcher->getData();
                    $peerId = \is_scalar($data) ? (string) $data : '';
                    if (!isset($states[$peerId]) || $states[$peerId]['done']) {
                        continue;
                    }

                    $stream = $states[$peerId]['stream'];

                    if ($watcher->hasTriggered(PollEvent::Error)) {
                        $states[$peerId]['done'] = true;
                        $watcher->remove();
                        $pending--;
                        continue;
                    }

                    if ($states[$peerId]['writeBuf'] !== '' && $watcher->hasTriggered(PollEvent::Write)) {
                        $written = \fwrite($stream, $states[$peerId]['writeBuf']);
                        if ($written !== false && $written > 0) {
                            $states[$peerId]['writeBuf'] = \substr($states[$peerId]['writeBuf'], $written);
                        }
                        if ($states[$peerId]['writeBuf'] === '') {
                            $watcher->modifyEvents([PollEvent::Read]);
                        }
                    } elseif ($watcher->hasTriggered(PollEvent::Read) || $watcher->hasTriggered(PollEvent::HangUp)) {
                        $chunk = \fread($stream, 65536);
                        if (\is_string($chunk) && $chunk !== '') {
                            $states[$peerId]['readBuf'] .= $chunk;
                        }

                        if (\str_contains($states[$peerId]['readBuf'], "\n") || \feof($stream)) {
                            $line = \strtok($states[$peerId]['readBuf'], "\r\n");
                            if (\is_string($line)) {
                                $replies[$peerId] = $this->openFrame($line, false);
                            }
                            $states[$peerId]['done'] = true;
                            $watcher->remove();
                            $pending--;
                        }
                    }
                }
            }
        } finally {
            foreach ($states as $st) {
                if ($st['watcher']->isActive()) {
                    $st['watcher']->remove();
                }
            }
        }

        return $replies;
    }

    /**
     * @param array<string, resource> $peerStreams
     * @return array<string, ExchangePacket>
     */
    private function exchangeInCoroutines(array $peerStreams, string $channel, mixed $payload, Duration $timeout): array
    {
        $tasks = [];
        foreach (\array_filter($peerStreams, \is_resource(...)) as $peerId => $stream) {
            $frame = $this->sealFrame((string) $peerId, $channel, $payload, false) . "\n";
            $tasks[$peerId] = static function () use ($stream, $frame, $timeout): string {
                \stream_set_blocking($stream, true);
                \stream_set_timeout($stream, $timeout->seconds, \intdiv($timeout->nanoseconds, 1000));
                while ($frame !== '') {
                    $written = \fwrite($stream, $frame);
                    if ($written === false || $written === 0) {
                        return '';
                    }
                    $frame = \substr($frame, $written);
                }

                return \trim((string) \fgets($stream));
            };
        }

        $replies = [];
        foreach ((isset(Atom::$app) ? Atom::$app->async : new Async())->all($tasks) as $peerId => $line) {
            if ($line !== '') {
                $replies[$peerId] = $this->openFrame($line, false);
            }
        }

        return $replies;
    }

    #[Override]
    public function registerCommands(Terminal $terminal): Terminal
    {
        return $terminal
            ->withCommand(
                'exchange:status',
                function (array $args, Terminal $term): int {
                    $redisState = $this->redisAdapter !== null && $this->redisAdapter->isAvailable()
                        ? 'Online (' . $this->redisAdapter->getDriverName() . ')'
                        : 'Standby / Direct Mode';

                    $term->table(
                        ['Property', 'Value'],
                        [
                            ['Module', $this->getName() . ' v' . $this->getVersion()],
                            ['Local Node ID', $this->localNodeId],
                            ['AEAD Cipher', \function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt') ? 'XChaCha20-Poly1305 IETF (libsodium)' : 'AES-256-GCM (OpenSSL)'],
                            ['Strict Peer ACL', $this->strictAuthorization ? 'enabled' : 'permissive'],
                            ['Authorized Peers', (string) \count($this->peerRules)],
                            ['Redis Transport', $redisState],
                            ['SQL Migrations', 'ae0001 (Atom/Modules/AtomExchange/migration)'],
                        ],
                    );
                    return 0;
                },
                'Display AtomExchange cryptographic cipher, peer ACL, checksum, and transport status',
            )
            ->withCommand(
                'exchange:keygen',
                static function (array $args, Terminal $term): int {
                    $xPair = ExchangeCipher::generateKeyPair();
                    $edPair = ExchangeCipher::generateSigningKeyPair();
                    $term->info('Generated X25519 ECDH keypair + Ed25519 node authenticity signing keypair:');
                    $term->writeln('  EXCHANGE_X25519_PUBLIC_KEY=' . $xPair['publicKey']);
                    $term->writeln('  EXCHANGE_X25519_SECRET_KEY=' . $xPair['secretKey']);
                    $term->writeln('  EXCHANGE_SIGNING_PUBLIC_KEY=' . $edPair['publicKey']);
                    $term->writeln('  EXCHANGE_SIGNING_SECRET_KEY=' . $edPair['secretKey']);
                    return 0;
                },
                'Generate X25519 ECDH and Ed25519 signing keypairs for zero-trust Atom peer exchange',
            );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function buildCipherFromOptions(#[SensitiveParameter] array $options): ExchangeCipher
    {
        $encryption = Settings::of($options)->section('encryption');
        $framing = Settings::of($options)->section('framing');

        $secret = $encryption->string('sharedSecret');
        if ($secret === '') {
            $secret = \bin2hex((new Randomizer(new Secure()))->getBytes(32));
        }

        return new ExchangeCipher(
            sharedSecret: $secret,
            keyId: $encryption->string('keyId', 'atmx-k1'),
            encryptEnabled: $encryption->bool('on', true),
            compressEnabled: $framing->bool('compress', true),
            compressThresholdBytes: $framing->int('compressThresholdBytes', 1024),
            maxFrameBytes: $framing->int('maxFrameBytes', 4_194_304),
            replayWindow: Duration::fromSeconds(\clamp($encryption->int('replayWindowSeconds', 30), 1, 3600)),
            maxReplayNonces: $encryption->int('maxReplayNonces', 4096),
            compressionCodec: $framing->string('compressionCodec', 'deflate'),
            compressionLevel: $framing->int('compressionLevel', 3),
            checksumAlgo: $framing->string('checksumAlgo', 'sha256'),
            signingSecretKeyHex: $encryption->string('signingSecretKey'),
            requireSignature: $encryption->bool('requireSignature'),
            maxExpansionRatio: $framing->int('maxExpansionRatio', 64),
            replayGuard: ReplayGuard::shared('exchange-replay'),
            replayScope: $this->localNodeId,
        );
    }

    private function assertPacketAuthorized(ExchangePacket $packet, ?string $requiredScope): void
    {
        if (
            $this->enforceRecipientMatch
            && $packet->recipientNodeId !== '*'
            && !\hash_equals($this->localNodeId, $packet->recipientNodeId)
        ) {
            throw new ForbiddenException("AtomExchange packet recipient mismatch (expected '{$this->localNodeId}', got '{$packet->recipientNodeId}').");
        }

        if (!$this->isPeerAuthorized($packet->senderNodeId, $packet->channel, $requiredScope)) {
            throw new ForbiddenException("AtomExchange peer '{$packet->senderNodeId}' is not authorized for channel '{$packet->channel}'.");
        }

        if ($requiredScope !== null && $requiredScope !== '' && $packet->scopes !== []) {
            $packetHasScope = \array_any(
                $packet->scopes,
                static fn(string $s): bool => $s === '*' || $s === $requiredScope,
            );
            if (!$packetHasScope) {
                throw new ForbiddenException("AtomExchange packet lacks required scope '{$requiredScope}'.");
            }
        }
    }
}
