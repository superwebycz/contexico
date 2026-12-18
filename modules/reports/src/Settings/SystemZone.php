<?php

namespace Reports\Settings;

use DateTimeZone;

/**
 * The time zone of the server, the default of the module's setting "Časové pásmo": the TZ variable, /etc/timezone,
 * the link /etc/localtime, then date.timezone of PHP. Null when none of them names an IANA zone (the module then uses
 * UTC and /check says so).
 */
final class SystemZone
{
    public function __construct(private readonly ?string $tz = null, private readonly string $timezoneFile = '/etc/timezone', private readonly string $localtime = '/etc/localtime', private readonly ?string $ini = null) {}

    public static function fromSystem(): self
    {
        $tz = (string) getenv('TZ');
        $ini = (string) ini_get('date.timezone');

        return new self($tz !== '' ? $tz : null, '/etc/timezone', '/etc/localtime', $ini !== '' ? $ini : null);
    }

    public function detect(): ?string
    {
        $file = is_file($this->timezoneFile) ? trim((string) strtok((string) file_get_contents($this->timezoneFile), "\n")) : '';
        $link = is_link($this->localtime) ? (string) readlink($this->localtime) : '';
        $linked = preg_match('#zoneinfo/(.+)$#', $link, $match) === 1 ? $match[1] : '';
        foreach ([ltrim((string) $this->tz, ':'), $file, $linked, (string) $this->ini] as $candidate) {
            $zone = $candidate === '' ? null : self::canonical($candidate);
            if ($zone !== null) {
                return $zone;
            }
        }

        return null;
    }

    /**
     * The exact name of an IANA zone (ignoring case), or null.
     */
    public static function canonical(string $name): ?string
    {
        $wanted = strtolower(trim($name));
        foreach (DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC) as $zone) {
            if (strtolower($zone) === $wanted) {
                return $zone;
            }
        }

        return null;
    }
}
