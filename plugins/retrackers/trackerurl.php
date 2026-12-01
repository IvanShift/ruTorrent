<?php

require_once(__DIR__ . '/../../php/commandargs.php');

// Shared with settings admission: these are the captured loader and native
// command boundaries, not a general-purpose URL syntax validator.
final class RetrackersTrackerURL
{
    // The schemes the loader and native accept, and their tracker types.
    public const SCHEMES = ['http://' => '1', 'https://' => '1', 'udp://' => '2'];
    public static function normalize($url)
    {
        return(trim($url, " \t\r\n\v\f"));
    }

    public static function type($url)
    {
        foreach (self::SCHEMES as $scheme => $type) {
            if (strpos($url, $scheme) === 0) {
                return($type);
            }
        }
        return(false);
    }

    // Enables or disables every tracker of the download in context that has this URL.
    public static function switchAction($url, $enable)
    {
        return('branch=' . RtorrentCommandArguments::quote(RtorrentCommandArguments::equals('t.url=', $url)) . ','
            . RtorrentCommandArguments::quote($enable ? 't.enable=' : 't.disable=') . ','
            . RtorrentCommandArguments::quote('cat='));
    }

    public static function representable($value)
    {
        return(is_string($value) && ($value === '' || $value[0] !== '$')
            && strpos($value, "\0") === false && strpos($value, "\r") === false);
    }

    public static function additionFailure($url)
    {
        if (!is_string($url)) {
            return('invalid-tracker-type');
        }
        if (self::type(self::normalize($url)) === false) {
            return('unsupported-tracker-scheme');
        }
        if (self::normalize($url) !== $url) {
            return('surrounding-tracker-whitespace');
        }
        if (!self::representable($url)) {
            return('invalid-tracker-characters');
        }
        return(null);
    }
}
