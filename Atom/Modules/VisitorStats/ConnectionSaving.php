<?php

declare(strict_types=1);

namespace Atom\Modules\VisitorStats;

use Atom\Config\Settings;
use Atom\DataBase\AutoMapped;
use Atom\DataBase\Database;
use Atom\DateTime\DateTime;
use Atom\HttpFoundation\Request;
use Atom\Log\T4LOG;
use Atom\Server\ServerIdentity;
use Atom\Types\Point;

/**
 * Saves the connection of a visitor in the table `connections`, or in the log when the application works without a database.
 */
final readonly class ConnectionSaving
{
    private const array TYPES = ['ip' => 'binary', 'server_uuid' => 'binary'];

    /** Lengths of the columns; longer texts sent by a browser are cut, so they never break the query. */
    private const array MAX_LENGTHS = [
        'isp' => 255,
        'lang' => 2,
        'city' => 100,
        'country' => 100,
        'user_agent' => 300,
        'browser_sec' => 100,
        'unique_id' => 30,
    ];

    public function __construct(
        private ?Database $database,
        private DateTime $datetime,
        private T4LOG $log,
        private ServerIdentity $server,
    ) {
    }

    /**
     * @param array<string, mixed> $browser
     * @param array<string, mixed> $connection
     * @param array<string, mixed> $bot
     * @return int Id of the row, 0 without a database
     */
    public function add(Request $request, array $browser, array $connection, array $bot): int
    {
        $data = $this->describe($request);
        $details = ['browser' => $browser, 'connection' => $connection, 'bot' => $bot];

        if ($this->database === null) {
            $this->log->info('Client connection recorded (noDB/stateless mode).', [...$data, 'raw_details' => $details, 'mode' => 'noDB']);

            return 0;
        }

        $row = [
            ...$data,
            'ip' => AutoMapped::mapValueFromPHP($data['ip'], 'binary'),
            'datetime' => AutoMapped::mapValueFromPHP($data['datetime'], 'datetime'),
            'raw_details' => AutoMapped::mapValueFromPHP($details, 'json'),
            'coordinates' => new Point(Settings::of($data)->float('x'), Settings::of($data)->float('y')),
            'server_uuid' => $this->server->toBinary(),
        ];
        unset($row['x'], $row['y']);

        return (int) $this->database->insertRow('connections', $row, self::TYPES);
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(Request $request): array
    {
        $server = $request->getServerParams();
        $known = Settings::of($server);
        $ip = $request->getClientIp(trustProxy: true);
        if (\filter_var($ip, \FILTER_VALIDATE_IP) === false) {
            $ip = '127.0.0.1';
        }

        $data = [
            'ip' => $ip,
            'isp' => $ip,
            'lang' => $known->string('GEOIP_COUNTRY_ISO_CODE', $known->string('GEOIP_COUNTRY_CODE')),
            'city' => $known->string('GEOIP_CITY'),
            'country' => $known->string('GEOIP_COUNTRY_NAME'),
            'user_agent' => $request->getUserAgent(),
            'browser_sec' => $request->getHeader('Sec-CH-UA'),
            'area_code' => self::number($server['GEOIP_AREA_CODE'] ?? $server['GEOIP_SUBDIVISION_GEONAME_ID'] ?? null),
            'dma_code' => self::number($server['GEOIP_DMA_CODE'] ?? $server['GEOIP_CONTINENT_GEONAME_ID'] ?? null),
            'region' => self::number($server['GEOIP_REGION'] ?? $server['GEOIP_REGISTERED_COUNTRY_GEONAME_ID'] ?? null) ?? 0,
            'unique_id' => $known->string('GEOIP_UNIQUE_ID', $known->string('UNIQUE_ID', $known->string('REQUEST_TIME', (string) \time()))),
            'datetime' => $this->datetime->now()->toSQL(),
            'x' => $known->float('GEOIP_LOCATION_LATITUDE', $known->float('GEOIP_LATITUDE')),
            'y' => $known->float('GEOIP_LOCATION_LONGITUDE', $known->float('GEOIP_LONGITUDE')),
        ];
        foreach (self::MAX_LENGTHS as $column => $length) {
            if (\is_string($data[$column])) {
                // A browser may send bytes that are not UTF-8, which the database would refuse.
                $data[$column] = \mb_substr(\mb_scrub($data[$column], 'UTF-8'), 0, $length, 'UTF-8');
            }
        }

        return $data;
    }

    /**
     * Some GeoIP databases give a letter code of the region, which does not fit in a column of numbers.
     */
    private static function number(mixed $value): ?int
    {
        return \is_numeric($value) ? (int) $value : null;
    }
}
