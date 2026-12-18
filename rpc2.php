<?php

/**
 * A filtered XMLRPC endpoint for rtorrent.
 *
 * Point your web server's XMLRPC location at this file instead of passing the
 * request straight to rtorrent's SCGI socket. The usual recipe —
 *
 *     location /RPC2 { include scgi_params; scgi_pass 127.0.0.1:5000; }
 *
 * — publishes rtorrent's whole command surface, execute.capture included, to
 * anyone who gets past the web server's authentication. rtorrent runs commands
 * as its own user, so that is a shell.
 *
 * This applies the same filtering ruTorrent's httprpc proxy applies, from the
 * same policy in conf/xmlrpc_proxy.php, and forwards what survives.
 *
 *     location = /RPC2 {
 *         # authenticate the caller however you already do
 *         include fastcgi_params;
 *         fastcgi_param SCRIPT_FILENAME /path/to/rutorrent/rpc2.php;
 *         fastcgi_param RUTORRENT_XMLRPC_ENDPOINT on;
 *         fastcgi_pass unix:/run/php/php-fpm.sock;
 *     }
 *
 * RUTORRENT_XMLRPC_ENDPOINT marks the location the operator chose. By
 * default the endpoint answers there only. Setting $XMLRPCEndpointOwnURL
 * to true in conf/config.php also exposes this file at its own URL, behind
 * the authentication the web server applies to the rest of ruTorrent.
 * Requests there need HTTP credentials or X-Requested-With, since a browser
 * can attach its cookies to requests initiated on another site.
 *
 * Both locations accept XMLRPC with text/xml or application/xml. Set
 * $XMLRPCEndpointGateways = true in conf/config.php only if every caller
 * may also use the gateway's trusted UI actions. Its form and JSON requests
 * bypass the XML command filter. All formats require an enabled proxy, a
 * valid policy and a configured directory boundary or explicit root grant.
 * Browser requests must pass the site's origin policy in either case.
 *
 * It does not authenticate. That is the web server's job here, exactly as it
 * is for ruTorrent itself.
 */

require_once __DIR__ . '/php/environment.php';
require_once(dirname(__FILE__) . '/conf/config.php');
require_once __DIR__ . '/php/utility/requests.php';

// Not reachable except from the location block the operator wrote for it,
// unless the operator has also opened its own URL.
if (!Requests::isRpc2Enabled()) {
    header('HTTP/1.1 404 Not Found');
    exit;
}
$rpc2OwnURL = !Requests::isRpc2OperatorLocation();

// XML posted with a form or JSON type still goes through the XML media
// check below. Never hand it to a gateway, even with a mode in the body.
$rpc2Type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
$rpc2Body = in_array($rpc2Type, ['application/x-www-form-urlencoded', 'application/json'], true)
    ? file_get_contents('php://input') : null;
$rpc2GatewayRequest = $rpc2Body !== null && substr(ltrim((string) $rpc2Body), 0, 1) !== '<';
if ($rpc2GatewayRequest) {
    require_once(__DIR__ . '/php/rpcdispatch.php');
} else {
    require_once(__DIR__ . '/php/xmlrpc_proxy.php');
}

if ($rpc2OwnURL) {
    rpc2_own_url_gate($rpc2GatewayRequest);
}

if (!require(dirname(__FILE__) . '/php/xmlrpc_proxy_policy.php')) {
    // Configuration failure must remain visible even if logging is off.
    rpc2_log('conf/xmlrpc_proxy.php exists but is not readable; proxy disabled', true);
    rpc2_refuse('503 Service Unavailable', 'XMLRPC proxy policy is not readable.');
}
// An explicit empty list stays an override. A tree with no policy file at
// all gets the shipped list, so this door and httprpc decide the same request.
//
// This door reads conf/xmlrpc_proxy.php and nothing else -- not
// plugins/httprpc/conf.php, where an install older than the shared file may
// still keep its list. Such an install used to get an empty list here, that
// is every multicall refused; it now gets the shipped default, which is wider
// than a list it trimmed on purpose. Move the list into conf/xmlrpc_proxy.php
// to have the one policy at both doors.
$rpc2Policy = XMLRPCProxy::policySettings(get_defined_vars());
if ($rpc2Policy['policyError'] !== null) {
    rpc2_log($rpc2Policy['policyError'], true);
    rpc2_refuse('503 Service Unavailable', $rpc2Policy['policyError']);
}

// The XML route and early refusals run without the profile bootstrap.
function rpc2_log($message, $force = false)
{
    global $rpc2Policy, $log_file;
    if (!$force && empty($rpc2Policy['log'])) {
        return;
    }
    $message = 'rpc2: ' . str_replace(["\r", "\n"], ' ', $message);
    try {
        $line = date('d.m.Y H:i:s') . ' ' . $message . "\n";
        if (!empty($log_file) && @file_put_contents($log_file, $line, FILE_APPEND | LOCK_EX) === strlen($line)) {
            return;
        }
    } catch (Throwable $error) {
        // An invalid path or a disabled writer can throw on PHP 8. Try the PHP log.
    }
    try {
        @error_log($message);
    } catch (Throwable $error) {
        // Even with both writers disabled the caller must receive the refusal.
    }
}

function rpc2_refuse($status, $message)
{
    global $rpc2GatewayRequest;
    if ($rpc2GatewayRequest) {
        RPCDispatch::refuse($status, $message);
    }
    header('HTTP/1.1 ' . $status);
    header('Content-Type: text/xml');
    echo XMLRPCProxy::faultXml($message);
    exit;
}

/**
 * One SCGI request to rtorrent, with the trust the policy decided on. It uses
 * the shared transport directly so this endpoint does not need ruTorrent's
 * settings bootstrap to make a call.
 */
function rpc2_send($payload, $trusted)
{
    require_once(dirname(__FILE__) . '/php/scgitransport.php');
    global $scgi_host, $rpcLogCalls;
    if (!empty($rpcLogCalls)) {
        rpc2_log('rpc-call request base64=' . base64_encode($payload), true);
    }
    $failure = null;
    $result = rSCGITransport::sendConfigured(
        $payload,
        $trusted,
        ['responseMode' => rSCGITransport::RESPONSE_BODY],
        $failure,
        $error,
    );
    if (!empty($rpcLogCalls)) {
        rpc2_log($result === null ? 'rpc-call response: transport-failed'
            : 'rpc-call response base64=' . base64_encode($result), true);
    }
    if ($result === null) {
        rpc2_log(($failure === 'connect-failed') ? 'cannot reach rtorrent at ' . $scgi_host . ': ' . $error
            : rSCGITransport::describeFailure($failure, $payload));
    }
    return $result;
}

// The credential rule is shared. Keep each protocol's error envelope.
function rpc2_own_url_gate($gateway)
{
    $credentials = !empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_SERVER['PHP_AUTH_USER']);
    if ($credentials || Requests::hasAjaxHeader()) {
        return;
    }
    if (!empty($_SERVER['HTTP_COOKIE'])) {
        rpc2_log('refused at its own URL: a cookie and no HTTP credentials or X-Requested-With header', true);
        $status = '403 Forbidden';
        $message = 'A cookie alone does not authorise ' . ($gateway ? '' : 'XMLRPC ') . 'requests here: '
            . 'send HTTP credentials, or the X-Requested-With header from a script on this site.';
    } else {
        // Avoid prompting a browser opening a page.
        if (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html') === false) {
            header('WWW-Authenticate: Basic realm="ruTorrent XMLRPC", charset="UTF-8"');
        }
        $status = '401 Unauthorized';
        $message = ($gateway ? 'Requests' : 'XMLRPC requests') . ' here need HTTP credentials.';
    }
    rpc2_refuse($status, $message);
}

if (!$rpc2GatewayRequest) {
    if (!isset($_SERVER['REQUEST_METHOD']) || ($_SERVER['REQUEST_METHOD'] !== 'POST')) {
        header('HTTP/1.1 405 Method Not Allowed');
        header('Allow: POST');
        exit;
    }

    // Browser forms can encode valid XML using text/plain name=value. Requiring
    // an XML media type forces cross-origin browser requests through CORS preflight.
    if (!in_array($rpc2Type, ['text/xml', 'application/xml'], true)) {
        rpc2_log('refused POST: XML Content-Type required', true);
        rpc2_refuse('415 Unsupported Media Type', $rpc2OwnURL
            ? 'XMLRPC requests here must be sent as text/xml or application/xml.' : 'XML Content-Type required.');
    }

    // This dedicated door preserves headerless raw XMLRPC clients, while browser
    // requests must pass the same Origin/Referer check as other mutation doors.
    $enableCSRFCheck = true;
    Requests::makeCSRFCheck();
}

// Apply the operator's policy before any profile or gateway can run.
$rpc2Disabled = XMLRPCProxy::disabledReason($rpc2Policy['mode']);
if ($rpc2Disabled !== null) {
    rpc2_log($rpc2Disabled);
    rpc2_refuse('403 Forbidden', $rpc2GatewayRequest
        ? 'This endpoint is disabled by $XMLRPCProxy.' : XMLRPCProxy::rejectionMessage(null));
}

// Both protocols can choose where a download is written. The shipped "/"
// confines nothing, so require an explicit decision even for gateway calls.
$rpc2Root = isset($topDirectory) ? trim($topDirectory) : '';
if ((($rpc2Root === '') || ($rpc2Root === '/')) && !$rpc2Policy['allowRootDirectory']) {
    rpc2_log('refusing to serve: $topDirectory is "' . $rpc2Root . '"'
        . ' and $XMLRPCProxyAllowRootDirectory is false');
    rpc2_refuse(
        '503 Service Unavailable',
        'This XMLRPC endpoint is not configured: set $topDirectory in conf/config.php '
        . 'to the directory downloads may be written under, or set '
        . '$XMLRPCProxyAllowRootDirectory = true in conf/xmlrpc_proxy.php to allow any path.',
    );
}

if ($rpc2GatewayRequest) {
    if (($XMLRPCEndpointGateways ?? false) !== true) {
        $message = 'RPC gateway requests are disabled. Set $XMLRPCEndpointGateways = true in conf/config.php to enable them.';
        rpc2_log($message, true);
        rpc2_refuse('403 Forbidden', $message);
    }
    // Return gateway errors as JSON before util.php's plain-text guards.
    rutorrent_apply_server_policy();
    RPCDispatch::checkRequest();
    require_once(__DIR__ . '/php/util.php');
    // A profile can narrow a server grant or, with CSRF off, grant one.
    RPCDispatch::checkOrigin();
    require_once(__DIR__ . '/php/rpcgateways.php');
    $rpc2Gateway = RPCDispatch::gatewayFor($rpc2Type, $rpc2Body);
    chdir(dirname($rpc2Gateway));
    require($rpc2Gateway);
    exit;
}

require_once(dirname(__FILE__) . '/php/xmlrpc_path.php');

$raw = file_get_contents('php://input');
if ($raw === false) {
    rpc2_log('could not read request body');
    rpc2_refuse('400 Bad Request', 'Could not read XMLRPC request.');
}
if ($raw === '') {
    rpc2_log('empty request body');
    rpc2_refuse('400 Bad Request', 'Empty XMLRPC request.');
}

$proxyOptions = ['directory' => [
    'root' => ($rpc2Root === '') ? '/' : $rpc2Root,
    'resolve' => ['XMLRPCPathResolver', 'deepestExistingAncestor'],
]];
if ($rpc2Policy['mode'] === 'sanitize') {
    // rpc2 does not load ruTorrent settings. Pin the native command ceiling
    // from the daemon itself before any caller-selected command is classified.
    $probe = XMLRPCProxy::daemonVersionProbe();
    $reply = rpc2_send($probe, false);
    $version = XMLRPCProxy::daemonVersionFromReply($reply);
    if ($version === null) {
        // Name a release this proxy has not reviewed, so the operator sees why.
        $why = XMLRPCProxy::daemonVersionRefusal($reply);
        rpc2_log('refusing request: rTorrent version unavailable or unsupported'
            . (($why === null) ? '' : ': ' . $why), true);
        rpc2_refuse('503 Service Unavailable', 'Could not verify the rTorrent version.'
            . (($why === null) ? '' : ' ' . $why . '.'));
    }
    $proxyOptions['rtorrentVersion'] = $version;
}
$decision = XMLRPCProxy::decide($raw, $rpc2Policy['mode'], $rpc2Policy['safeParams'], $rpc2Policy['allowLocalPaths'], $proxyOptions);
foreach (XMLRPCProxy::decisionLogLines($decision, $rpc2Policy) as $line) {
    rpc2_log($line);
}

if ($decision['action'] !== 'send') {
    // The filter refused this call; rtorrent never saw it. Name the command so
    // the caller is told what it may not do, in the same words the httprpc door
    // renders from XMLRPCProxy::rejectionFault() for the same refusal -- one
    // refusal must not read as two different answers depending on which door
    // took it.
    $refused = isset($decision['method']) ? $decision['method'] : null;
    rpc2_refuse('403 Forbidden', XMLRPCProxy::rejectionMessage($refused));
}

$result = rpc2_send($decision['payload'], $decision['trusted']);
if ($result === null) {
    rpc2_refuse('502 Bad Gateway', 'Could not complete the rTorrent XMLRPC request.');
}

header('Content-Type: text/xml');
header('Content-Length: ' . strlen($result));
echo $result;
