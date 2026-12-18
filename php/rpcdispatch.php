<?php

// rpc2.php speaks raw XMLRPC. A request that asks in a gateway's vocabulary
// instead -- mode=list, mode=fls, ... posted as a form, or the same fields as
// a JSON object -- is handed to the one enabled gateway (see rpcgateways.php),
// which sees the form in $_POST and the full encoded field sequence in
// $HTTP_RAW_POST_DATA. php://input still holds the original request bytes.
//
// JSON carries the fields listed below and is turned into a form. The
// optional nomsg and names switches are used by list and fls respectively.
// It is not a way to name raw methods: those go as XMLRPC, through the
// filter rpc2.php applies.
//
// rpc2.php decides by the request's type whether it is one, and only then
// loads ruTorrent's bootstrap (php/util.php, at the top level, where a user's
// own conf/config.php has to land), php/rpcgateways.php and this file, and
// calls gatewayFor(): the XMLRPC path does not pay for any of them.
class RPCDispatch
{
    // The fields a gateway request has, in the order a form carries them,
    // and whether each may be given more than once.
    private const FIELDS = [ 'mode' => false, 'cid' => false, 'hash' => true, 's' => true, 'v' => true, 'cmd' => true,
        'nomsg' => false, 'names' => false ];

    public static function checkRequest()
    {
        global $enableCSRFCheck;
        if (!isset($_SERVER['REQUEST_METHOD']) || ($_SERVER['REQUEST_METHOD'] !== 'POST')) {
            header('Allow: POST');
            self::refuse('405 Method Not Allowed', 'Gateway requests are POSTed.');
        }
        if (!empty($enableCSRFCheck)) {
            self::checkOrigin();
        }
    }

    public static function checkOrigin()
    {
        if (Requests::hasBrowserHeaders() && !Requests::isFromThisSite()) {
            rpc2_log('refused a gateway request sent from another site', true);
            self::refuse('403 Forbidden', 'Gateway requests are not accepted from another site.');
        }
    }

    // The action.php of the gateway that answers this request, with the
    // request rewritten as the form it would have posted there.
    public static function gatewayFor($type, $body)
    {
        $gateway = RPCGateways::active($error);
        if (is_null($gateway)) {
            FileUtil::toLog('rpc2: ' . $error);
            self::refuse('503 Service Unavailable', $error);
        }

        if (!is_string($body)) {
            self::refuse('400 Bad Request', 'Could not read the request.');
        }
        if ($type === 'application/json') {
            $body = self::formOf($body);
            parse_str($body, $fields);
            $_POST = $fields;
            $_REQUEST = $fields;
            $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
            $_SERVER['CONTENT_LENGTH'] = (string) strlen($body);
        }
        if (!isset($_POST['mode']) || !is_string($_POST['mode']) || ($_POST['mode'] === '')) {
            self::refuse('400 Bad Request', 'A gateway request names a mode.');
        }
        $GLOBALS['HTTP_RAW_POST_DATA'] = $body;
        return($gateway['action']);
    }

    public static function refuse($status, $message)
    {
        header('HTTP/1.1 ' . $status);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([ 'error' => $message ]);
        exit;
    }

    // The form a JSON gateway request stands for.
    private static function formOf($json)
    {
        $request = json_decode($json, true);
        if (!is_array($request) || (count($request) && self::isList($request))) {
            self::refuse('400 Bad Request', 'A JSON gateway request is an object.');
        }
        $pairs = [];
        foreach (self::FIELDS as $name => $repeats) {
            if (!array_key_exists($name, $request)) {
                continue;
            }
            $values = $request[$name];
            if (!is_array($values)) {
                $values = [ $values ];
            } elseif (!$repeats || !self::isList($values)) {
                self::refuse('400 Bad Request', 'The JSON field ' . $name . ' is ' . ($repeats ? 'a value or a list of values.' : 'a single value.'));
            }
            foreach ($values as $value) {
                if (!is_string($value) && !is_int($value) && !is_float($value)) {
                    self::refuse('400 Bad Request', 'The JSON field ' . $name . ' holds strings or numbers.');
                }
                $pairs[] = $name . '=' . rawurlencode((string) $value);
            }
            unset($request[$name]);
        }
        if (count($request)) {
            self::refuse('400 Bad Request', 'A JSON gateway request has no field '
                . implode(', ', array_map('strval', array_keys($request))) . '.');
        }
        return(implode('&', $pairs));
    }

    // array_is_list(), which arrived in PHP 8.1.
    private static function isList($array)
    {
        return(!count($array) || (array_keys($array) === range(0, count($array) - 1)));
    }
}
