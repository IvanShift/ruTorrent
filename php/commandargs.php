<?php

/** The rTorrent command parser's quoting and literal-argument boundary. */
class RtorrentCommandArguments
{
    public static function quote($value)
    {
        // Escape backslashes first so the quote escape is not escaped again.
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }

    // A condition: the getter's result is this literal string. cat= keeps
    // the literal a value, so it must not start with '$' (isLiteral()).
    public static function equals($getter, $value)
    {
        return 'equal=' . self::quote($getter) . ',' . self::quote('cat=' . self::quote($value));
    }

    public static function isLiteral($value)
    {
        // The daemon evaluates a leading '$' after removing quotes; NUL ends
        // command text or argv. Neither can represent the caller's literal.
        return is_string($value)
            && (!isset($value[0]) || $value[0] !== '$')
            && strpos($value, "\0") === false;
    }
}
