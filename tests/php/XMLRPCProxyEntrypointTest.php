<?php

require_once(__DIR__ . '/TestCase.php');
require_once(__DIR__ . '/ExpectedDiagnostics.php');
require_once(__DIR__ . '/PermissionsBiteFixture.php');
require_once(__DIR__ . '/TestHttpServer.php');
require_once(__DIR__ . '/TestTree.php');
require_once(__DIR__ . '/../../php/scgitransport.php');

/**
 * These tests exercise the two HTTP doors, not a reimplementation of them.
 * Each case copies the production entrypoint and proxy byte-for-byte, then
 * stubs only their dependencies below that boundary in a fresh PHP server.
 */
class XMLRPCProxyEntrypointTest extends TestCase
{
    public const ORDINARY_PAYLOAD = '<?xml version="1.0"?><methodCall><methodName>system.client_version</methodName><params></params></methodCall>';
    public const ORDINARY_LENGTH = 109;
    public const ORDINARY_SHA256 = 'da404e3c00f2949eaae852190dce9909c81734f86e0f1c833c99f59003d9cdf3';

    public const CANONICAL_MULTICALL_PAYLOAD = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<methodCall><methodName>d.multicall2</methodName><params><param><value><string></string></value></param><param><value><string>default</string></value></param><param><value><string>d.stop=\"\"</string></value></param></params></methodCall>";
    public const CANONICAL_MULTICALL_LENGTH = 275;
    public const CANONICAL_MULTICALL_SHA256 = 'd92ec179c05929f0f8eebd4c6325a27a5fba884907c8cbb2e7c37c3b0f636908';
    public const CANONICAL_SYSTEM_BATCH_SHA256 = '640d88150e348f7cfc7a070a4c0d78d41fceab4b7a99517c6ff29de9bb7abadc';
    public const BUILT_IN_POLICY_WARNING = 'WARNING: using [built-in policy]; no XMLRPCProxySafeParams override is configured';
    private $sourceRoot;

    public function setUp()
    {
        $this->sourceRoot = realpath(__DIR__ . '/../..');
        if ($this->sourceRoot === false) {
            throw new Exception('could not locate the production source root');
        }
    }

    public function testD4BothDoorsRejectOldAliasesAndKeepNativeListings()
    {
        $alias = '<?xml version="1.0"?><methodCall><methodName>my_shell_alias</methodName>'
            . '<params></params></methodCall>';
        $newGetter = '<?xml version="1.0"?><methodCall><methodName>d.multicall2</methodName>'
            . '<params><param><value><string></string></value></param>'
            . '<param><value><string>main</string></value></param>'
            . '<param><value><string>d.base_path.realpath.or_empty=/outside</string></value></param>'
            . '</params></methodCall>';
        $native = str_replace('d.base_path.realpath.or_empty=/outside', 'd.name=', $newGetter);
        foreach (['action', 'rpc2'] as $door) {
            foreach ([$alias, $newGetter] as $xml) {
                $result = $this->runEntrypoint($door, $xml, true, 'success', 'shipped', false, '0.9.8');
                $this->assertHttp(
                    $result,
                    '403 Forbidden',
                    $door === 'action' ? 'text/xml; charset=UTF-8' : 'text/xml;charset=UTF-8',
                );
                $this->assertEquals(
                    0,
                    $result['state']['sends'],
                    $door . ' refuses the old-daemon alias without forwarding it',
                );
            }
            $result = $this->runEntrypoint($door, $native, true, 'success', 'shipped', false, '0.9.8');
            $this->assertHttp(
                $result,
                '200 OK',
                $door === 'action' ? 'text/xml; charset=UTF-8' : 'text/xml;charset=UTF-8',
            );
            $this->assertEquals(
                1,
                $result['state']['sends'],
                $door . ' preserves a native 0.9.8 listing',
            );
        }
    }

    public function testOldDaemonBothDoorsForwardNativeReadAndLoadShapes()
    {
        $hash = str_repeat('A', 40);
        $param = function ($value) {
            return '<param><value><string>' . $value . '</string></value></param>';
        };
        $call = function ($method, $params) use ($param) {
            return '<?xml version="1.0"?><methodCall><methodName>' . $method
                . '</methodName><params>' . implode('', array_map($param, $params))
                . '</params></methodCall>';
        };
        $cases = [
            'listing' => $call('d.multicall2', ['', 'main', 'd.name=']),
            'tracker URLs' => $call('t.multicall', [$hash, '', 't.url=']),
            'torrent load' => $call('load.start', ['', 'https://example.test/x.torrent']),
        ];
        foreach (['action', 'rpc2'] as $door) {
            foreach ($cases as $name => $xml) {
                $result = $this->runEntrypoint($door, $xml, true, 'success', 'shipped', false, '0.9.8');
                $this->assertHttp(
                    $result,
                    '200 OK',
                    $door === 'action' ? 'text/xml; charset=UTF-8' : 'text/xml;charset=UTF-8',
                );
                $this->assertEquals(
                    1,
                    $result['state']['version_probes'],
                    $door . ' probes the simulated old version before ' . $name,
                );
                $this->assertEquals(
                    1,
                    $result['state']['sends'],
                    $door . ' forwards one ' . $name . ' call after the version probe',
                );
                $this->assertTrue(
                    $result['state']['trusted'],
                    $door . ' forwards ' . $name . ' with the evaluated trust setting',
                );
            }
        }
    }

    public function testRpc2RejectsCrossOriginPlainFormBeforeForwarding()
    {
        // A text/plain HTML form emits name=value. Its separator can be the
        // required equals sign in the XML declaration, yielding valid XMLRPC.
        $formName = '<?xml version';
        $formValue = '"1.0"?><methodCall><methodName>d.stop</methodName>'
            . '<params><param><value><string>' . str_repeat('A', 40)
            . '</string></value></param></params></methodCall>';
        $formBody = $formName . '=' . $formValue . "\r\n";
        $result = $this->runEntrypoint(
            'rpc2',
            $formBody,
            true,
            'success',
            'shipped',
            false,
            '0.16.24',
            null,
            [
                'Content-Type' => 'text/plain',
                'Origin' => 'http://foreign.test',
                'Sec-Fetch-Site' => 'cross-site',
            ],
        );
        $this->assertHttp($result, '415 Unsupported Media Type', 'text/xml;charset=UTF-8');
        $this->assertEquals(
            0,
            $result['state']['sends'],
            'a browser form cannot forward a mutating XMLRPC call',
        );
        $this->assertTrue(
            strpos($result['rpc2logs'], 'XML Content-Type required') !== false,
            'the media-type refusal is visible',
        );
        $headerless = $this->runEntrypoint(
            'rpc2',
            $formBody,
            true,
            'success',
            'shipped',
            false,
            '0.16.24',
            null,
            ['Content-Type' => 'text/plain'],
        );
        $this->assertTrue(
            strpos($headerless['status'], '415 Unsupported Media Type') !== false,
            'a browser without Origin or Fetch Metadata still cannot submit plain XML',
        );
        $this->assertEquals(
            0,
            $headerless['state']['sends'],
            'a headerless browser form never reaches the daemon',
        );
    }

    public function testRpc2RejectsForeignXmlOriginAndKeepsExternalClients()
    {
        $xml = $this->allowedXml();
        $foreign = $this->runEntrypoint(
            'rpc2',
            $xml,
            true,
            'success',
            'shipped',
            false,
            '0.16.24',
            null,
            [
                'Origin' => 'http://foreign.test',
                'Sec-Fetch-Site' => 'cross-site',
            ],
        );
        $this->assertTrue(
            strpos($foreign['status'], '403 Forbidden') !== false,
            'foreign XML origin is refused',
        );
        $this->assertEquals(
            0,
            $foreign['state']['sends'],
            'foreign XML never reaches the daemon',
        );
        $opaque = $this->runEntrypoint(
            'rpc2',
            $xml,
            true,
            'success',
            'shipped',
            false,
            '0.16.24',
            null,
            ['Origin' => 'null'],
        );
        $this->assertTrue(
            strpos($opaque['status'], '403 Forbidden') !== false,
            'opaque browser origin is refused',
        );
        $this->assertEquals(
            0,
            $opaque['state']['sends'],
            'opaque XML never reaches the daemon',
        );
        $same = $this->runEntrypoint(
            'rpc2',
            $xml,
            true,
            'success',
            'shipped',
            false,
            '0.16.24',
            null,
            [
                'Origin' => 'http://127.0.0.1',
                'Sec-Fetch-Site' => 'same-origin',
            ],
        );
        $this->assertTrue(
            strpos($same['status'], '200 OK') !== false && $same['state']['sends'] === 1,
            'same-origin XML reaches the daemon',
        );
        $raw = $this->runEntrypoint('rpc2', $xml, true, 'success', 'shipped', false, '0.16.24');
        $this->assertTrue(
            strpos($raw['status'], '200 OK') !== false && $raw['state']['sends'] === 1,
            'headerless external XMLRPC client remains compatible',
        );
    }

    public function testD4Rpc2RejectsUnreadableVersionBeforeForwarding()
    {
        $result = $this->runEntrypoint(
            'rpc2',
            $this->allowedXml(),
            true,
            'success',
            'shipped',
            false,
            'unparseable',
        );
        $this->assertHttp($result, '503 Service Unavailable', 'text/xml;charset=UTF-8');
        $this->assertTrue(
            strpos($result['body'], 'Could not verify the rTorrent version.') !== false,
            'the caller sees why the version gate refused this request',
        );
        $this->assertEquals(
            0,
            $result['state']['sends'],
            'no client command is sent when the version probe is unparseable',
        );
        $this->assertTrue(
            strpos($result['rpc2logs'], 'rTorrent version unavailable or unsupported') !== false,
            'the refusal is visible even when routine proxy logging is disabled',
        );
    }


    public function testBothDoorsServeReviewedDaemonsSince1626()
    {
        // docker tests/smoke/default.sh failed here with 503 on a 0.16.26 daemon.
        $listing = '<?xml version="1.0"?><methodCall><methodName>d.multicall2</methodName>'
            . '<params><param><value><string></string></value></param>'
            . '<param><value><string>main</string></value></param>'
            . '<param><value><string>d.name=</string></value></param>'
            . '</params></methodCall>';
        foreach (['0.16.26', '0.16.27', '0.16.28', '0.16.29', '0.16.30', '0.16.31', '0.16.32'] as $version) {
            foreach (['action', 'rpc2'] as $door) {
                foreach (['listing' => $listing, 'version read' => $this->allowedXml()] as $name => $xml) {
                    $result = $this->runEntrypoint($door, $xml, true, 'success', 'shipped', false, $version);
                    $this->assertHttp(
                        $result,
                        '200 OK',
                        $door === 'action' ? 'text/xml; charset=UTF-8' : 'text/xml;charset=UTF-8',
                    );
                    $this->assertEquals(
                        1,
                        $result['state']['version_probes'],
                        $door . ' probes the ' . $version . ' daemon before the ' . $name,
                    );
                    $this->assertEquals(
                        1,
                        $result['state']['sends'],
                        $door . ' forwards the ' . $name . ' to a reviewed ' . $version . ' daemon',
                    );
                    $this->assertSameStrict(
                        $name === 'listing',
                        $result['state']['trusted'],
                        $door . ' keeps the checked trust of the ' . $name . ' on ' . $version,
                    );
                }
            }
        }
    }

    public function testBothDoorsNameAnUnreviewedDaemonRelease()
    {
        $reason = 'rTorrent 0.16.33 is not a supported version (supported: 0.9.8 and 0.16.0 to 0.16.32)';
        foreach (['action', 'rpc2'] as $door) {
            $result = $this->runEntrypoint(
                $door,
                $this->allowedXml(),
                true,
                'success',
                'shipped',
                false,
                '0.16.33',
            );
            $this->assertHttp(
                $result,
                '503 Service Unavailable',
                $door === 'action' ? 'text/html; charset=UTF-8' : 'text/xml;charset=UTF-8',
            );
            $this->assertEquals(
                0,
                $result['state']['sends'],
                $door . ' sends no client command to an unreviewed release',
            );
            $this->assertTrue(
                strpos($result['body'], 'Could not verify the rTorrent version. ' . $reason . '.') !== false,
                $door . ' tells the caller which release was refused',
            );
            $line = 'refusing request: rTorrent version unavailable or unsupported: ' . $reason;
            if ($door === 'action') {
                $this->assertTrue(
                    in_array('httprpc: ' . $line, $result['state']['logs'], true),
                    'httprpc names the refused release in the app log',
                );
            } else {
                $this->assertTrue(
                    strpos($result['rpc2logs'], 'rpc2: ' . $line) !== false,
                    'rpc2 names the refused release in its log',
                );
            }
        }
    }

    /**
     * Each answer fails one part of the filter that decides whether a daemon's
     * reply is repeated: the suffix characters, the end anchor, the digit
     * lengths. Both doors then keep the generic refusal in the body and the
     * log line, with nothing of the reply in either.
     */
    public function testBothDoorsRepeatOnlyAPlainReleaseInTheRefusal()
    {
        $generic = 'Could not verify the rTorrent version.';
        $line = 'refusing request: rTorrent version unavailable or unsupported';
        foreach (['0.16.28-<b>', '0.16.28-<svg/onload=alert(1)>', '0.16.28-a"b',
            "0.16.28\n", '1234.16.28', '0.16.1234'] as $version) {
            foreach (['action', 'rpc2'] as $door) {
                $label = $door . ' ' . json_encode($version);
                $result = $this->runEntrypoint(
                    $door,
                    $this->allowedXml(),
                    true,
                    'success',
                    'shipped',
                    false,
                    $version,
                );
                $this->assertEquals(0, $result['state']['sends'], $label . ' sends no client command');
                if ($door === 'action') {
                    $this->assertHttp($result, '503 Service Unavailable', 'text/html; charset=UTF-8', $generic);
                    $this->assertTrue(
                        in_array('httprpc: ' . $line, $result['state']['logs'], true),
                        $label . ' logs the generic refusal',
                    );
                    $this->assertTrue(
                        strpos(implode("\n", $result['state']['logs']), 'is not a supported version') === false,
                        $label . ' names no release in the app log',
                    );
                } else {
                    $this->assertHttp($result, '503 Service Unavailable', 'text/xml;charset=UTF-8');
                    $this->assertSameStrict(
                        $generic,
                        $this->faultString($result['body']),
                        $label . ' answers the generic fault',
                    );
                    $this->assertRpc2Log($result, $line, $label . ' logs the generic refusal');
                    $this->assertTrue(
                        strpos($result['rpc2logs'], 'is not a supported version') === false,
                        $label . ' names no release in its log',
                    );
                }
            }
        }
    }

    /**
     * The filter is not the only layer: httprpc escapes the named release for
     * its text/html 503 and rpc2 writes it as XML text. With the filter
     * widened in the copied tree, markup in a daemon's answer still reaches
     * neither body as markup.
     */
    public function testBothDoorsEscapeTheNamedReleaseWithoutTheFilter()
    {
        $widen = ['php/xmlrpc_proxy.php' => [
            '(?:[-+][A-Za-z0-9._-]{1,32})?$/D\', $text))' => '(?:[-+][^\r\n]{1,64})?$/D\', $text))']];
        $version = '0.16.28-<svg/onload=alert(1)>"\'&';
        $why = 'rTorrent ' . $version . ' is not a supported version (supported: 0.9.8 and 0.16.0 to 0.16.32)';
        foreach (['action', 'rpc2'] as $door) {
            $result = $this->runEntrypoint(
                $door,
                $this->allowedXml(),
                true,
                'success',
                'shipped',
                false,
                $version,
                null,
                [],
                $widen,
            );
            $this->assertEquals(0, $result['state']['sends'], $door . ' sends no client command');
            $this->assertTrue(
                strpos($result['body'], '<svg') === false,
                $door . ' does not echo markup from the daemon answer',
            );
            if ($door === 'action') {
                $this->assertHttp(
                    $result,
                    '503 Service Unavailable',
                    'text/html; charset=UTF-8',
                    'Could not verify the rTorrent version. ' . htmlspecialchars($why, ENT_QUOTES, 'UTF-8') . '.',
                );
                $this->assertTrue(in_array(
                    'httprpc: refusing request: rTorrent version unavailable or unsupported: ' . $why,
                    $result['state']['logs'],
                    true,
                ), 'the widened filter reaches the httprpc log');
            } else {
                $this->assertHttp($result, '503 Service Unavailable', 'text/xml;charset=UTF-8');
                $this->assertSameStrict(
                    'Could not verify the rTorrent version. ' . $why . '.',
                    $this->faultString($result['body']),
                    'rpc2 carries the release as XML text',
                );
            }
        }
    }

    public function testD4HttprpcFreshVersionOverridesStaleNewerSettingsCache()
    {
        $xml = '<?xml version="1.0"?><methodCall><methodName>d.multicall2</methodName>'
            . '<params><param><value><string></string></value></param>'
            . '<param><value><string>main</string></value></param>'
            . '<param><value><string>d.base_path.realpath.or_empty=</string></value></param>'
            . '</params></methodCall>';
        $result = $this->runEntrypoint(
            'action',
            $xml,
            true,
            'success',
            'shipped',
            false,
            '0.9.8',
            '0.16.22',
        );
        $this->assertHttp($result, '403 Forbidden', 'text/xml; charset=UTF-8');
        $this->assertEquals(
            1,
            $result['state']['version_probes'],
            'httprpc checks the live daemon rather than the cached settings version',
        );
        $this->assertEquals(
            0,
            $result['state']['sends'],
            'a newer cached version cannot authorize a nonnative trusted slot',
        );
    }

    public function testD4HttprpcUnreadableFreshVersionStopsBeforeClientCommand()
    {
        $result = $this->runEntrypoint(
            'action',
            $this->allowedXml(),
            true,
            'success',
            'shipped',
            false,
            'unparseable',
            '0.16.22',
        );
        $this->assertHttp($result, '503 Service Unavailable', 'text/html; charset=UTF-8');
        $this->assertEquals(
            0,
            $result['state']['sends'],
            'httprpc cannot authorize a request with an unreadable fresh version',
        );
        $this->assertTrue(in_array(
            'httprpc: refusing request: rTorrent version unavailable or unsupported',
            $result['state']['logs'],
            true,
        ), 'the refusal is visible in the app log');
    }

    public function testHttprpcUnreadableInputReturnsClassified400()
    {
        $result = $this->runUnreadable('action', true);
        $this->assertHttp(
            $result,
            '400 Bad Request',
            'text/html; charset=UTF-8',
            'Could not read XMLRPC request.',
        );
        $this->assertFullTranscript(
            'httprpc',
            $result['state'],
            0,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            [['event' => 'response', 'door' => 'httprpc']],
        );
        $this->assertEquals(['xmlrpc-proxy: could not read request body'], $result['state']['logs']);
    }

    public function testHttprpcEmptyInputReturnsClassified400()
    {
        $result = $this->runEntrypoint('action', '', true);
        $this->assertHttp($result, '400 Bad Request', 'text/html; charset=UTF-8', 'Empty XMLRPC request.');
        $this->assertFullTranscript(
            'httprpc',
            $result['state'],
            0,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            [['event' => 'response', 'door' => 'httprpc']],
        );
        $this->assertEquals(['xmlrpc-proxy: empty request body'], $result['state']['logs']);
    }

    public function testHttprpcInputFailuresDoNotLogWhenDisabled()
    {
        $unreadable = $this->runUnreadable('action', false);
        $this->assertHttp(
            $unreadable,
            '400 Bad Request',
            'text/html; charset=UTF-8',
            'Could not read XMLRPC request.',
        );
        $this->assertFullTranscript(
            'httprpc unreadable',
            $unreadable['state'],
            0,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            [['event' => 'response', 'door' => 'httprpc']],
        );
        $this->assertEquals([], $unreadable['state']['logs']);

        $empty = $this->runEntrypoint('action', '', false);
        $this->assertHttp($empty, '400 Bad Request', 'text/html; charset=UTF-8', 'Empty XMLRPC request.');
        $this->assertFullTranscript(
            'httprpc empty',
            $empty['state'],
            0,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            [['event' => 'response', 'door' => 'httprpc']],
        );
        $this->assertEquals([], $empty['state']['logs']);
    }

    public function testHttprpcRefusalReturnsNamed403AndStops()
    {
        $result = $this->runEntrypoint('action', $this->deniedXml(), true);
        $this->assertHttp($result, '403 Forbidden', 'text/xml; charset=UTF-8');
        $this->assertTrue(
            strpos($result['body'], '<i4>-501</i4>') !== false,
            'httprpc refusal returns the XMLRPC -501 envelope',
        );
        $this->assertTrue(
            strpos(
                $result['body'],
                "The command 'execute.capture' was rejected by this server.",
            ) !== false,
            'httprpc refusal names the refused command',
        );
        $this->assertFullTranscript(
            'httprpc',
            $result['state'],
            0,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            [['event' => 'response', 'door' => 'httprpc']],
        );
    }

    public function testHttprpcTransportFailureReturnsNeutral500AndStops()
    {
        $result = $this->runEntrypoint('action', $this->allowedXml(), true, 'false');
        $this->assertHttp(
            $result,
            '500 Server Error',
            'text/html; charset=UTF-8',
            'Could not complete the rTorrent XMLRPC request.',
        );
        $this->assertFullTranscript(
            'httprpc',
            $result['state'],
            1,
            self::ORDINARY_PAYLOAD,
            self::ORDINARY_LENGTH,
            self::ORDINARY_SHA256,
            null,
            null,
            false,
            null,
            rSCGITransport::RESPONSE_BODY,
            [
                ['event' => 'send', 'door' => 'httprpc', 'trusted' => false, 'sends' => 1],
                ['event' => 'response', 'door' => 'httprpc'],
            ],
        );
    }

    public function testHttprpcHeaderlessEofExplainsAcceptedConnection()
    {
        $result = $this->runEntrypoint('action', $this->allowedXml(), true, 'closed-before-headers');
        $this->assertHttp(
            $result,
            '500 Server Error',
            'text/html; charset=UTF-8',
            'rTorrent closed the SCGI connection before sending response headers. '
            . 'A long-running request may have hit the daemon\'s SCGI timeout.',
        );
        $this->assertTrue(
            strpos($result['body'], 'Is rTorrent running?') === false,
            'headerless EOF does not imply the daemon was unreachable',
        );
        $this->assertFullTranscript(
            'httprpc headerless EOF',
            $result['state'],
            1,
            self::ORDINARY_PAYLOAD,
            self::ORDINARY_LENGTH,
            self::ORDINARY_SHA256,
            null,
            null,
            false,
            null,
            rSCGITransport::RESPONSE_BODY,
            [
                ['event' => 'send', 'door' => 'httprpc', 'trusted' => false, 'sends' => 1],
                ['event' => 'response', 'door' => 'httprpc'],
            ],
        );
    }

    public function testRpc2OptInCallTranscriptIncludesSentAndReturnedXml()
    {
        $xml = $this->allowedXml();
        $quiet = $this->runEntrypoint('rpc2', $xml, false);
        $this->assertTrue(
            strpos($quiet['rpc2logs'], 'rpc-call request base64=') === false,
            'ordinary rpc2 traffic does not write the raw call transcript',
        );
        $logged = $this->runEntrypoint('rpc2', $xml, false, 'success', 'shipped', true);
        $this->assertHttp($logged, '200 OK', 'text/xml;charset=UTF-8');
        $this->assertTrue(
            $logged['state']['sends'] === 1,
            'opt-in logging does not add an RPC send',
        );
        $this->assertTrue(
            strpos($logged['rpc2logs'], 'rpc-call request base64=' . base64_encode($xml)) !== false,
            'opt-in rpc2 logging records the exact sent XML',
        );
        $this->assertTrue(
            strpos($logged['rpc2logs'], 'rpc-call response base64=' . base64_encode($logged['body'])) !== false,
            'opt-in rpc2 logging records the returned XML body',
        );
        $failure = $this->runEntrypoint('rpc2', $xml, false, 'false', 'shipped', true);
        $this->assertHttp($failure, '502 Bad Gateway', 'text/xml;charset=UTF-8');
        $this->assertTrue(
            strpos($failure['rpc2logs'], 'rpc-call request base64=' . base64_encode($xml)) !== false
            && strpos($failure['rpc2logs'], 'rpc-call response: transport-failed') !== false,
            'failed transports are diagnosed without pretending to have a reply',
        );
    }

    public function testHttprpcReturnsOnlyTheCompleteXmlBody()
    {
        $result = $this->runEntrypoint('action', $this->allowedXml(), true);
        $this->assertHttp(
            $result,
            '200 OK',
            'text/xml; charset=UTF-8',
            "<?xml version=\"1.0\"?>\n<methodResponse><params><param><value><string>SCGI-REPLY</string></value></param></params></methodResponse>",
        );
        $this->assertEquals(
            rSCGITransport::RESPONSE_BODY,
            $result['state']['response_mode'],
            'httprpc asks the transport for exactly the XML body',
        );
        $this->assertTrue(
            $result['state']['sends'] === 1 && $result['state']['responses'] === 1,
            'the complete body is sent and published once',
        );
    }

    public function testRpc2UnreadableInputReturnsClassified400()
    {
        $result = $this->runUnreadable('rpc2', true);
        $this->assertHttp($result, '400 Bad Request', 'text/xml;charset=UTF-8');
        $this->assertTrue(
            strpos($result['body'], 'Could not read XMLRPC request.') !== false,
            'rpc2 unreadable input uses the exact client message',
        );
        $this->assertTrue(
            strpos($result['body'], '<i4>-501</i4>') !== false,
            'rpc2 unreadable input returns the XMLRPC -501 envelope',
        );
        $this->assertRpc2Log(
            $result,
            'could not read request body',
            'rpc2 logs the classified unreadable-input reason',
        );
        $this->assertFullTranscript(
            'rpc2',
            $result['state'],
            0,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            [],
        );
    }

    public function testRpc2EmptyInputReturnsClassified400()
    {
        $result = $this->runEntrypoint('rpc2', '', true);
        $this->assertHttp($result, '400 Bad Request', 'text/xml;charset=UTF-8');
        $this->assertTrue(
            strpos($result['body'], 'Empty XMLRPC request.') !== false,
            'rpc2 empty input uses the exact client message',
        );
        $this->assertTrue(
            strpos($result['body'], 'post_max_size') === false,
            'rpc2 does not speculate about post_max_size in the client fault',
        );
        $this->assertRpc2Log(
            $result,
            'empty request body',
            'rpc2 logs the classified empty-input reason',
        );
        $this->assertFullTranscript(
            'rpc2',
            $result['state'],
            0,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            [],
        );
    }

    public function testRpc2RefusalRendersTheSharedNamedMessage()
    {
        $result = $this->runEntrypoint('rpc2', $this->deniedXml(), true);
        $this->assertHttp($result, '403 Forbidden', 'text/xml;charset=UTF-8');
        $this->assertTrue(
            strpos(
                $result['body'],
                "The command 'execute.capture' was rejected by this server.",
            ) !== false,
            'rpc2 refusal names the refused command',
        );
        $this->assertTrue(
            strpos($result['body'], '<i4>-501</i4>') !== false,
            'rpc2 refusal returns the XMLRPC -501 envelope',
        );
        $this->assertFullTranscript(
            'rpc2',
            $result['state'],
            0,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            [],
        );
    }



    public function testDisabledProxyDoesNotSendSocketAllocationRequests()
    {
        $xml = '<methodCall><methodName>system.sockets.adjust_alloc</methodName><params></params></methodCall>';
        foreach (['action', 'rpc2'] as $door) {
            $result = $this->runEntrypoint($door, $xml, true, 'success', 'off');
            $this->assertTrue(
                strpos($result['status'], '403 Forbidden') !== false
                && $result['state']['sends'] === 0,
                $door . ' disabled proxy refuses before any socket action send',
            );
        }
    }
    public function testBothDoorsRejectMalformedOrMixedSocketRequestsWithoutSend()
    {
        $malformed = '<methodCall><methodName>system.sockets.adjust_alloc</methodName>';
        $badShape = '<methodCall><methodName>system.sockets.adjust_alloc</methodName>'
            . '<params><param><value><string>extra</string></value></param></params></methodCall>';
        $denied = '<methodCall><methodName>system.multicall</methodName><params><param>'
            . '<value><array><data>'
            . '<value><struct><member><name>methodName</name><value><string>system.sockets.adjust_alloc</string></value></member>'
            . '<member><name>params</name><value><array><data></data></array></value></member></struct></value>'
            . '<value><struct><member><name>methodName</name><value><string>execute.capture</string></value></member>'
            . '<member><name>params</name><value><array><data></data></array></value></member></struct></value>'
            . '</data></array></value></param></params></methodCall>';
        $plainText = '<methodCall><methodName>d.custom1.set</methodName><params>'
            . '<param><value><string>' . str_repeat('A', 40) . '</string></value></param>'
            . '<param><value><string>system.sockets. is plain text</string></value></param>'
            . '</params></methodCall>';
        foreach (['action', 'rpc2'] as $door) {
            foreach ([$malformed, $denied] as $xml) {
                $r = $this->runEntrypoint($door, $xml, true);
                $this->assertTrue(
                    strpos($r['status'], '403') !== false && $r['state']['sends'] === 0,
                    $door . ' refuses malformed or denied socket XML without contacting rTorrent',
                );
            }
            $r = $this->runEntrypoint($door, $badShape, true);
            $this->assertTrue(
                strpos($r['status'], '200') !== false && $r['state']['sends'] === 1
                && $r['state']['trusted'] === false && $r['state']['payload'] === $badShape,
                $door . ' leaves even an extra socket argument to the daemon untrusted gate',
            );
            $r = $this->runEntrypoint($door, $plainText, true);
            $this->assertTrue(
                strpos($r['status'], '200') !== false && $r['state']['sends'] === 1,
                $door . ' sends a harmless argument containing a socket method name only once',
            );
        }
    }

    public function testBothDoorsForwardSocketMutatorsWithoutTrustAndRelayDaemonRefusal()
    {
        $xml = '<methodCall><methodName>system.sockets.adjust_alloc</methodName><params></params></methodCall>';
        $setter = '<methodCall><methodName>system.sockets.files.max_alloc.set</methodName>'
            . '<params><param><value><string></string></value></param>'
            . '<param><value><i8>1048576</i8></value></param></params></methodCall>';
        $batch = $this->systemBatchXml([
            ['system.sockets.files.max_alloc.set', ['', 1048576]],
            ['system.sockets.adjust_alloc', []],
        ]);
        foreach (['action', 'rpc2'] as $door) {
            foreach ([$xml, $setter] as $direct) {
                $r = $this->runEntrypoint($door, $direct, true, 'socket-refused');
                $this->assertTrue(
                    strpos($r['status'], '200 OK') !== false
                    && $r['state']['sends'] === 1 && $r['state']['trusted'] === false
                    && $r['state']['payload'] === $direct,
                    $door . ' forwards the direct socket method once without trust',
                );
                $this->assertTrue(
                    strpos($r['body'], '<i4>-507</i4>') !== false,
                    $door . ' relays the daemon untrusted refusal without changing its fault code',
                );
            }
            $r = $this->runEntrypoint($door, $batch, true);
            $this->assertTrue(
                strpos($r['status'], '200 OK') !== false
                && $r['state']['sends'] === 1 && $r['state']['trusted'] === false,
                $door . ' forwards a homogeneous socket batch untrusted once',
            );
        }
    }

    public function testBothDoorsApplySharedPolicyFromSymlinkedConfVolume()
    {
        foreach (['action', 'rpc2'] as $door) {
            $r = $this->runEntrypoint(
                $door,
                $this->viewActionXml(),
                true,
                'success',
                'symlink',
            );
            $this->assertTrue(
                strpos($r['status'], '403 Forbidden') !== false
                && $r['state']['sends'] === 0
                && strpos($r['body'], '<i4>-501</i4>') !== false,
                $door . ' applies the volume policy override and refuses the write',
            );
        }
    }

    public function testBothDoorsDecideTheSameTrustForTheSameRequest()
    {
        // Routine decision lines are call tracing: $rpcLogCalls shows them.
        $httprpc = $this->runEntrypoint('action', $this->viewActionXml(), true, 'success', 'shipped', true);
        $this->assertEquals(
            true,
            $httprpc['state']['trusted'],
            'httprpc sends a view-action multicall on a trusted connection',
        );
        $this->assertTrue(
            in_array(
                'xmlrpc-proxy: trusted: d.multicall2 (3 params)',
                $httprpc['state']['logs'],
                true,
            ),
            'httprpc rebuilt the multicall from the shared policy',
        );

        $rpc2 = $this->runEntrypoint('rpc2', $this->viewActionXml(), true, 'success', 'shipped', true);
        $this->assertRpc2Log(
            $rpc2,
            'trusted: d.multicall2 (3 params)',
            'rpc2 reaches that same decision on that same request',
        );
        $this->assertTrue(
            strpos($rpc2['rpc2logs'], 'untrusted') === false,
            'and neither door falls back to forwarding it untrusted',
        );
    }

    public function testBothDoorsForwardSonarrImportedViewWithoutTrust()
    {
        $hash = str_repeat('a', 40);
        $xml = '<?xml version="1.0"?><methodCall><methodName>d.views.push_back_unique</methodName><params>'
            . '<param><value><string>' . $hash . '</string></value></param>'
            . '<param><value><string>sonarr_imported</string></value></param>'
            . '</params></methodCall>';
        foreach (['action', 'rpc2'] as $door) {
            $r = $this->runEntrypoint($door, $xml, true);
            $this->assertTrue(
                strpos($r['status'], '200 OK') !== false
                && $r['state']['sends'] === 1 && $r['state']['trusted'] === false,
                $door . ' forwards the Sonarr view call without trust',
            );
            $this->assertTrue(
                $r['state']['payload_sha256'] === hash('sha256', $xml),
                $door . ' keeps the exact direct-call bytes',
            );
        }
    }

    public function testBothDoorsDenyOldLoadAndSizeLimitAliases()
    {
        foreach (['load_start', 'set_xmlrpc_size_limit'] as $method) {
            foreach (['action', 'rpc2'] as $door) {
                $xml = '<?xml version="1.0"?><methodCall><methodName>' . $method
                    . '</methodName><params></params></methodCall>';
                $r = $this->runEntrypoint($door, $xml, true);
                $this->assertTrue(
                    strpos($r['status'], '403 Forbidden') !== false
                    && $r['state']['sends'] === 0,
                    $door . ' denies the ' . $method . ' legacy bypass before transport',
                );
            }
        }
    }

    public function testBothDoorsSendAllUntrustedReadBatchesWithoutTrust()
    {
        $xml = '<?xml version="1.0"?><methodCall><methodName>system.multicall</methodName><params>'
            . '<param><value><array><data><value><struct>'
            . '<member><name>methodName</name><value><string>system.client_version</string></value></member>'
            . '<member><name>params</name><value><array><data></data></array></value></member>'
            . '</struct></value></data></array></value></param></params></methodCall>';
        foreach (['action', 'rpc2'] as $door) {
            $r = $this->runEntrypoint($door, $xml, true);
            $this->assertTrue(
                strpos($r['status'], '200 OK') !== false
                && $r['state']['sends'] === 1 && $r['state']['trusted'] === false,
                $door . ' sends an all-untrusted read batch without a trusted connection',
            );
        }
    }

    public function testBothDoorsAcceptExactShowPeersReadExpressions()
    {
        $expression = 'cat="$t.multicall=d.hash=,t.scrape_complete=,cat={#}"';
        $xml = '<?xml version="1.0"?><methodCall><methodName>d.multicall2</methodName><params>'
            . '<param><value><string></string></value></param>'
            . '<param><value><string>main</string></value></param>'
            . '<param><value><string>d.hash=</string></value></param>'
            . '<param><value><string>' . $expression . '</string></value></param>'
            . '</params></methodCall>';
        foreach (['action', 'rpc2'] as $door) {
            $r = $this->runEntrypoint($door, $xml, true);
            $this->assertTrue(
                strpos($r['status'], '200 OK') !== false
                && $r['state']['sends'] === 1 && $r['state']['trusted'] === true,
                $door . ' accepts the exact read-only tracker expression',
            );
            $this->assertTrue(
                strpos($r['state']['payload'], $expression) !== false,
                $door . ' retains the captured tracker expression',
            );
        }
    }

    public function testBothDoorsTrustStopBatchAndKeepGetSavePathBatchesUntrusted()
    {
        $hash = str_repeat('A', 40);
        $stop = $this->systemBatchXml([
            ['d.stop', [$hash]], ['d.close', [$hash]],
        ]);
        foreach (['action', 'rpc2'] as $door) {
            $result = $this->runEntrypoint($door, $stop, true, 'success', 'none', true);
            $this->assertTrue(
                strpos($result['status'], '200 OK') !== false
                && $result['state']['sends'] === 1 && $result['state']['trusted'] === true,
                $door . ' sends the checked raw WebUI stop batch once',
            );
            $log = ($door === 'rpc2') ? $result['rpc2logs'] : implode("\n", $result['state']['logs']);
            $this->assertEquals(
                2,
                substr_count($log, '[built-in policy]'),
                $door . ' marks the outer stop batch and one fallback warning',
            );
            $this->assertEquals(
                2,
                count(preg_grep(
                    '/xmlrpc-proxy: |rpc2: (?!rpc-call )/',
                    array_filter(explode("\n", trim($log)), 'strlen'),
                )),
                $door . ' traces one batch summary beside one fallback warning',
            );
            $quiet = $this->runEntrypoint($door, $stop, true, 'success', 'none');
            $this->assertTrue(
                $quiet['state']['sends'] === 1 && $quiet['state']['trusted'] === true,
                $door . ' sends the same batch without call tracing',
            );
            $quietLog = ($door === 'rpc2') ? $quiet['rpc2logs'] : implode("\n", $quiet['state']['logs']);
            $this->assertEquals(
                0,
                substr_count($quietLog, self::BUILT_IN_POLICY_WARNING),
                $door . ' stays silent about the fallback for a routine batch without tracing',
            );
            $this->assertTrue(
                strpos($quietLog, 'trusted:') === false,
                $door . ' omits the routine batch decision without tracing',
            );
            foreach (['d.base_path', 'd.get_base_path'] as $method) {
                $path = $this->systemBatchXml([
                    ['d.open', [$hash]], [$method, [$hash]],
                    ['d.close', [$hash]],
                ]);
                $r = $this->runEntrypoint($door, $path, true);
                $this->assertTrue(
                    strpos($r['status'], '200 OK') !== false
                    && $r['state']['sends'] === 1 && $r['state']['trusted'] === false
                    && strpos($r['state']['payload'], '<string>' . $method . '</string>') !== false
                    && strpos($r['state']['payload'], '<string>d.open</string>') !== false
                    && strpos($r['state']['payload'], '<string>d.close</string>') !== false,
                    $door . ' transports every ' . $method . ' getsavepath member once without trust',
                );
            }
            $bad = $this->systemBatchXml([
                ['d.stop', [$hash]], ['d.close', [$hash, 'extra']],
            ]);
            $result = $this->runEntrypoint($door, $bad, true);
            $this->assertTrue(
                strpos($result['status'], '403 Forbidden') !== false
                && $result['state']['sends'] === 0,
                $door . ' rejects an unvalidated close member without sending any batch',
            );
        }
    }

    public function testBothDoorsRejectMalformedCloseBeforeItCanSkipClosedHook()
    {
        $hash = str_repeat('A', 40);
        $direct = function ($params) {
            $xml = '<methodCall><methodName>d.close</methodName><params>';
            foreach ($params as $param) {
                $xml .= '<param><value><string>' . $param . '</string></value></param>';
            }
            return $xml . '</params></methodCall>';
        };
        $malformedBatch = $this->systemBatchXml([
            ['d.close', [$hash, 'extra']],
            ['d.close', [$hash, 'extra']],
        ]);
        foreach (['action', 'rpc2'] as $door) {
            $valid = $this->runEntrypoint($door, $direct([$hash]), true, 'success', 'none');
            $this->assertTrue(
                strpos($valid['status'], '200 OK') !== false
                && $valid['state']['sends'] === 1 && $valid['state']['trusted'] === true,
                $door . ' forwards exact d.close(hash) trusted so event.download.closed can run',
            );
            foreach (['extra', ''] as $extra) {
                $bad = $this->runEntrypoint($door, $direct([$hash, $extra]), true, 'success', 'none');
                $this->assertTrue(
                    strpos($bad['status'], '403 Forbidden') !== false
                    && $bad['state']['sends'] === 0,
                    $door . ' refuses extra d.close argument before untrusted close can skip the hook',
                );
            }
            $batch = $this->runEntrypoint($door, $malformedBatch, true, 'success', 'none');
            $this->assertTrue(
                strpos($batch['status'], '403 Forbidden') !== false
                && $batch['state']['sends'] === 0,
                $door . ' refuses a homogeneous malformed close batch before any hook bypass',
            );
        }
    }

    public function testBothDoorsKeepHomogeneousFallbackAndReverseMixedBatchUntrusted()
    {
        $hash = str_repeat('A', 40);
        $fallback = $this->systemBatchXml([
            ['d.views.push_back_unique', [$hash, 'sonarr_imported']],
            ['d.views.push_back_unique', [$hash, 'radarr_imported']],
        ]);
        $mixed = $this->systemBatchXml([
            ['d.wibble.set', [$hash, '1']],
            ['d.stop', [$hash]],
        ]);
        foreach (['action', 'rpc2'] as $door) {
            foreach (['sonarr_imported', 'radarr_imported'] as $view) {
                $direct = '<methodCall><methodName>d.views.push_back_unique</methodName><params>'
                    . '<param><value><string>' . $hash . '</string></value></param>'
                    . '<param><value><string>' . $view . '</string></value></param>'
                    . '</params></methodCall>';
                $single = $this->runEntrypoint($door, $direct, true);
                $this->assertTrue(
                    strpos($single['status'], '200 OK') !== false
                    && $single['state']['sends'] === 1 && $single['state']['trusted'] === false,
                    $door . ' forwards ' . $view . ' individually without trust',
                );
            }
            $ok = $this->runEntrypoint($door, $fallback, true);
            $this->assertTrue(
                strpos($ok['status'], '200 OK') !== false
                && $ok['state']['sends'] === 1 && $ok['state']['trusted'] === false,
                $door . ' sends a homogeneous fallback batch without trust',
            );
            $no = $this->runEntrypoint($door, $mixed, true);
            $this->assertTrue(
                strpos($no['status'], '200 OK') !== false
                && $no['state']['sends'] === 1 && $no['state']['trusted'] === false,
                $door . ' sends an untrusted-first mixed batch once without trust',
            );
            if (!is_string($no['state']['payload']) || $no['state']['payload'] === '') {
                continue;
            }
            $sent = simplexml_load_string($no['state']['payload']);
            $members = $sent->params->param->value->array->data->value;
            $this->assertTrue(
                count($members) === 2
                && (string) $members[0]->struct->member[0]->value->string === 'd.wibble.set'
                && (string) $members[1]->struct->member[0]->value->string === 'd.stop'
                && (string) $members[0]->struct->member[1]->value->array->data->value[1]->string === '1',
                $door . ' transports both mixed members in order with their values',
            );
        }
    }

    public function testBothDoorsTrustOnlyFullyCheckedSystemMulticalls()
    {
        $hash = str_repeat('A', 40);
        $member = function ($method) use ($hash) {
            return '<value><struct><member><name>methodName</name><value><string>'
                . $method . '</string></value></member><member><name>params</name>'
                . '<value><array><data><value><string>' . $hash . '</string></value></data></array>'
                . '</value></member></struct></value>';
        };
        $wrap = function ($members) {
            return '<methodCall><methodName>system.multicall</methodName><params>'
                . '<param><value><array><data>' . $members . '</data></array></value></param>'
                . '</params></methodCall>';
        };
        $allowed = $wrap($member('d.stop') . $member('d.start'));
        $mixed = $wrap($member('d.stop') . $member('system.client_version'));
        foreach (['action', 'rpc2'] as $door) {
            $ok = $this->runEntrypoint($door, $allowed, true);
            $this->assertTrue(
                strpos($ok['status'], '200 OK') !== false
                && $ok['state']['sends'] === 1 && $ok['state']['trusted'] === true,
                $door . ' sends a fully checked WebUI batch exactly once as trusted',
            );
            $this->assertTrue(
                $ok['state']['payload_length'] === 703
                && $ok['state']['payload_sha256'] === self::CANONICAL_SYSTEM_BATCH_SHA256,
                $door . ' sends the canonical checked batch bytes',
            );
            $untrusted = $this->runEntrypoint($door, $mixed, true, 'untrusted-refused');
            $this->assertTrue(
                strpos($untrusted['status'], '200 OK') !== false
                && $untrusted['state']['sends'] === 1 && $untrusted['state']['trusted'] === false,
                $door . ' sends a trusted-first mixed batch once without trust',
            );
            $this->assertTrue(
                strpos((string) $untrusted['state']['payload'], '<string>d.stop</string>') !== false
                && strpos((string) $untrusted['state']['payload'], '<string>system.client_version</string>') !== false,
                $door . ' transports both admitted mixed member methods',
            );
            $this->assertTrue(
                strpos($untrusted['body'], '<i4>-507</i4>') !== false,
                $door . ' relays a daemon refusal after sending the mixed batch',
            );
        }
    }

    /**
     * An install without conf/xmlrpc_proxy.php is not an install that meant to
     * forbid every command parameter, and treating it as one is how a client
     * loses its labels and its directories for a reason nothing on its side can
     * see. Measured on the live instance 2026-09-12: the container replaces
     * conf/ with a volume seeded once, long before that file existed, so the
     * policy reached the door only while a second copy of the list lived in
     * plugins/httprpc/conf.php -- and upstream #3251 removed that copy.
     *
     * A missing explicit policy is named once in each PHP request/runtime
     * context, on the first decision that logs a line (here a call trace). A
     * routine forward without tracing logs nothing, as a polling client would
     * otherwise add a line to every request.
     */
    public function testHttprpcNamesTheBuiltInPolicyInOneDecisionLine()
    {
        $quiet = $this->runEntrypoint('action', $this->viewActionXml(), true, 'success', 'none');
        $this->assertHttp($quiet, '200 OK', 'text/xml; charset=UTF-8');
        $this->assertEquals(
            [],
            $quiet['state']['logs'],
            'a routine forward without tracing logs nothing, the fallback warning included',
        );
        $result = $this->runEntrypoint('action', $this->viewActionXml(), true, 'success', 'none', true);
        $this->assertHttp($result, '200 OK', 'text/xml; charset=UTF-8');
        $this->assertTrue($result['policy_exists'] === false, 'the policy file is absent');
        $this->assertEquals(
            ['xmlrpc-proxy: trusted: d.multicall2 (3 params) [built-in policy]',
                'xmlrpc-proxy: ' . self::BUILT_IN_POLICY_WARNING],
            $result['state']['logs'],
            'one traced decision accompanies one runtime fallback warning',
        );
        $this->assertFullTranscript(
            'httprpc',
            $result['state'],
            1,
            self::CANONICAL_MULTICALL_PAYLOAD,
            self::CANONICAL_MULTICALL_LENGTH,
            self::CANONICAL_MULTICALL_SHA256,
            null,
            null,
            true,
            null,
            rSCGITransport::RESPONSE_BODY,
            [
                ['event' => 'send', 'door' => 'httprpc', 'trusted' => true, 'sends' => 1],
                ['event' => 'response', 'door' => 'httprpc'],
            ],
        );
    }

    public function testRpc2FallsBackToTheBuiltInPolicyToo()
    {
        $quiet = $this->runEntrypoint('rpc2', $this->viewActionXml(), true, 'success', 'none');
        $this->assertHttp($quiet, '200 OK', 'text/xml;charset=UTF-8');
        $this->assertEquals(
            '',
            trim($quiet['rpc2logs']),
            'a routine forward without tracing logs nothing, the fallback warning included',
        );
        $result = $this->runEntrypoint('rpc2', $this->viewActionXml(), true, 'success', 'none', true);
        $this->assertHttp($result, '200 OK', 'text/xml;charset=UTF-8');
        $this->assertTrue($result['policy_exists'] === false, 'the shared policy file is absent');
        $this->assertRpc2Log($result, 'trusted: d.multicall2 (3 params) [built-in policy]', 'the decision names its fallback policy');
        $this->assertTrue(
            count(preg_grep('/rpc2: (?!rpc-call )/', explode("\n", trim($result['rpc2logs'])))) === 2,
            'one runtime warning is emitted beside the traced call',
        );
        $this->assertFullTranscript(
            'rpc2',
            $result['state'],
            1,
            self::CANONICAL_MULTICALL_PAYLOAD,
            self::CANONICAL_MULTICALL_LENGTH,
            self::CANONICAL_MULTICALL_SHA256,
            '127.0.0.1',
            1,
            true,
            ['timeout' => 30, 'transferTimeout' => null, 'maxResponseBytes' => null],
            rSCGITransport::RESPONSE_BODY,
            [['event' => 'send', 'door' => 'rpc2', 'trusted' => true, 'sends' => 1]],
        );
    }

    public function testBothDoorsWarnOnceWhenTheBuiltInPolicyRefuses()
    {
        $action = $this->runEntrypoint('action', $this->deniedXml(), true, 'success', 'none');
        $this->assertHttp($action, '403 Forbidden', 'text/xml; charset=UTF-8');
        $logs = $action['state']['logs'];
        $this->assertEquals(2, count($logs), 'action logs the refusal and one fallback warning');
        $this->assertTrue(
            strpos($logs[0], 'rejected (') !== false && substr($logs[0], -strlen(' [built-in policy]')) === ' [built-in policy]',
            'action refusal keeps its built-in policy suffix: ' . $logs[0],
        );
        $this->assertEquals('xmlrpc-proxy: ' . self::BUILT_IN_POLICY_WARNING, $logs[1], 'action warns after the refusal');
        $rpc2 = $this->runEntrypoint('rpc2', $this->deniedXml(), true, 'success', 'none');
        $this->assertHttp($rpc2, '403 Forbidden', 'text/xml;charset=UTF-8');
        $this->assertRpc2Log($rpc2, self::BUILT_IN_POLICY_WARNING, 'rpc2 warns after the refusal');
        $this->assertEquals(
            1,
            substr_count($rpc2['rpc2logs'], self::BUILT_IN_POLICY_WARNING),
            'rpc2 warns once',
        );
        $this->assertEquals(
            1,
            substr_count($rpc2['rpc2logs'], 'rejected ('),
            'rpc2 logs the refusal',
        );
        $this->assertEquals(
            1,
            substr_count($rpc2['rpc2logs'], '[built-in policy]' . "\n"),
            'rpc2 refusal keeps its built-in policy suffix',
        );
    }

    public function testBothDoorsCanDisableBuiltInPolicyDecisionLogging()
    {
        foreach (['action', 'rpc2'] as $door) {
            $result = $this->runEntrypoint($door, $this->viewActionXml(), false, 'success', 'none');
            $this->assertTrue(
                $result['state']['sends'] === 1 && $result['state']['trusted'] === true,
                $door . ' keeps fallback transport available with decision logging disabled',
            );
            $this->assertEquals(
                [],
                $result['state']['logs'],
                $door . ' emits no FileUtil decision log when disabled',
            );
            $this->assertEquals(
                '',
                $result['rpc2logs'],
                $door . ' emits no standalone decision log when disabled',
            );
        }
    }

    public function testExplicitRestrictedAndEmptyPoliciesOverrideDefaultsAtBothDoors()
    {
        foreach (['restricted', 'empty'] as $policy) {
            foreach (['action', 'rpc2'] as $door) {
                $r = $this->runEntrypoint($door, $this->viewActionXml(), true, 'success', $policy);
                $this->assertTrue(strpos($r['status'], '403') !== false, $door . ' honors the ' . $policy . ' override');
                $this->assertTrue($r['state']['sends'] === 0, 'an override refusal never reaches transport');
                $logs = $door === 'rpc2' ? $r['rpc2logs'] : implode(' ', $r['state']['logs']);
                $this->assertTrue(
                    strpos($logs, '[built-in policy]') === false,
                    $door . ' labels the ' . $policy . ' override as explicit policy',
                );
                $xml = str_replace('d.stop=', 'd.name=', $this->viewActionXml());
                $r = $this->runEntrypoint($door, $xml, true, 'success', $policy);
                $this->assertTrue($r['state']['sends'] === 1 && $r['state']['trusted'] === true, 'read-only listing remains available under a restricted setter policy');
            }
        }
    }

    public function testPluginOnlyEmptyPolicyOverridesHttprpcButNotRpc2()
    {
        $action = $this->runEntrypoint(
            'action',
            $this->viewActionXml(),
            true,
            'success',
            'plugin_empty',
        );
        $this->assertHttp($action, '403 Forbidden', 'text/xml; charset=UTF-8');
        $this->assertTrue(
            $action['state']['sends'] === 0,
            'the plugin override refuses httprpc before reaching the daemon',
        );
        $rpc2 = $this->runEntrypoint(
            'rpc2',
            $this->viewActionXml(),
            true,
            'success',
            'plugin_empty',
        );
        $this->assertHttp($rpc2, '200 OK', 'text/xml;charset=UTF-8');
        $this->assertTrue(
            $rpc2['state']['sends'] === 1 && $rpc2['state']['trusted'] === true,
            'rpc2 keeps the shared policy and does not import the plugin override',
        );
    }

    public function testInvalidExplicitPolicyFailsVisiblyAtBothDoors()
    {
        foreach ([true, false] as $logging) {
            foreach ([['action', 'null'], ['rpc2', 'null'],
                ['action', 'plugin_null']] as $case) {
                list($door, $policy) = $case;
                $r = $this->runEntrypoint($door, $this->viewActionXml(), $logging, 'success', $policy);
                $this->assertTrue(
                    strpos($r['status'], '503') !== false,
                    $door . ' refuses an invalid policy with a visible HTTP status',
                );
                $this->assertHttp(
                    $r,
                    '503 Service Unavailable',
                    $door === 'action' ? 'text/xml; charset=UTF-8' : 'text/xml;charset=UTF-8',
                );
                $this->assertTrue(
                    strpos($r['body'], '<i4>-501</i4>') !== false,
                    $door . ' returns a parseable XMLRPC fault for invalid policy',
                );
                $this->assertTrue(
                    strpos($r['body'], 'XMLRPCProxySafeParams') !== false,
                    $door . ' names the invalid policy key in the response',
                );
                $this->assertTrue(
                    $r['state']['sends'] === 0,
                    $door . ' does not reach rTorrent with an invalid policy',
                );
                $log = $door === 'rpc2' ? $r['rpc2logs'] : implode(' ', $r['state']['logs']);
                $this->assertTrue(
                    strpos($log, 'XMLRPCProxySafeParams must be an array') !== false,
                    $door . ' logs the configuration error with routine logging ' . ($logging ? 'on' : 'off'),
                );
            }
        }
    }

    public function testUnreadablePolicyFailsClosedAtBothDoors()
    {
        if (testSkipUnlessPermissionsBite('an unreadable conf/xmlrpc_proxy.php fails closed at both doors')) {
            return;
        }
        foreach ([true, false] as $logging) {
            foreach (['action', 'rpc2'] as $door) {
                $r = $this->runEntrypoint($door, $this->viewActionXml(), $logging, 'success', 'unreadable');
                $this->assertTrue(strpos($r['status'], '503') !== false, $door . ' refuses an unreadable policy instead of widening it');
                $this->assertHttp(
                    $r,
                    '503 Service Unavailable',
                    $door === 'action' ? 'text/xml; charset=UTF-8' : 'text/xml;charset=UTF-8',
                );
                $this->assertTrue(
                    strpos($r['body'], '<i4>-501</i4>') !== false,
                    $door . ' returns a parseable XMLRPC fault for unreadable policy',
                );
                $this->assertTrue($r['state']['sends'] === 0, 'unreadable policy never reaches transport');
                $log = $door === 'rpc2' ? $r['rpc2logs'] : implode(' ', $r['state']['logs']);
                $this->assertTrue(
                    strpos($log, 'exists but is not readable') !== false,
                    $door . ' reports the configuration failure with routine logging ' . ($logging ? 'on' : 'off'),
                );
            }
        }
    }

    public function testBothDoorsRejectMalformedOwnedCallWith403And501()
    {
        $malformedXml = '<?xml version="1.0"?><methodCall><methodName>load.start</methodName><params></params></methodCall>';
        $httprpc = $this->runEntrypoint('action', $malformedXml, true);
        $this->assertHttp($httprpc, '403 Forbidden', 'text/xml; charset=UTF-8');
        $this->assertTrue(
            strpos($httprpc['body'], '<i4>-501</i4>') !== false,
            'httprpc malformed load refusal returns the XMLRPC -501 envelope',
        );
        $this->assertTrue(
            strpos(
                $httprpc['body'],
                "The command 'load.start' was rejected by this server.",
            ) !== false,
            'httprpc malformed load refusal names load.start',
        );
        $this->assertFullTranscript(
            'httprpc',
            $httprpc['state'],
            0,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            [['event' => 'response', 'door' => 'httprpc']],
        );

        $rpc2 = $this->runEntrypoint('rpc2', $malformedXml, true);
        $this->assertHttp($rpc2, '403 Forbidden', 'text/xml;charset=UTF-8');
        $this->assertTrue(
            strpos(
                $rpc2['body'],
                "The command 'load.start' was rejected by this server.",
            ) !== false,
            'rpc2 malformed load refusal names load.start',
        );
        $this->assertTrue(
            strpos($rpc2['body'], '<i4>-501</i4>') !== false,
            'rpc2 malformed load refusal returns the XMLRPC -501 envelope',
        );
        $this->assertFullTranscript(
            'rpc2',
            $rpc2['state'],
            0,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            [],
        );
    }

    public function testBothDoorsRejectNestedMulticallDenialNamingOuterMethod()
    {
        $nestedDeniedXml = '<?xml version="1.0"?><methodCall><methodName>d.multicall2</methodName>'
            . '<params><param><value><string></string></value></param>'
            . '<param><value><string>main</string></value></param>'
            . '<param><value><string>execute.capture=/bin/id</string></value></param>'
            . '</params></methodCall>';
        $httprpc = $this->runEntrypoint('action', $nestedDeniedXml, true);
        $this->assertHttp($httprpc, '403 Forbidden', 'text/xml; charset=UTF-8');
        $this->assertTrue(
            strpos($httprpc['body'], '<i4>-501</i4>') !== false,
            'httprpc nested denial returns XMLRPC -501 envelope',
        );
        $this->assertTrue(
            strpos(
                $httprpc['body'],
                "The command 'd.multicall2' was rejected by this server.",
            ) !== false,
            'httprpc nested denial names outer method d.multicall2',
        );
        $this->assertFullTranscript(
            'httprpc',
            $httprpc['state'],
            0,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            [['event' => 'response', 'door' => 'httprpc']],
        );

        $rpc2 = $this->runEntrypoint('rpc2', $nestedDeniedXml, true);
        $this->assertHttp($rpc2, '403 Forbidden', 'text/xml;charset=UTF-8');
        $this->assertTrue(
            strpos(
                $rpc2['body'],
                "The command 'd.multicall2' was rejected by this server.",
            ) !== false,
            'rpc2 nested denial names outer method d.multicall2',
        );
        $this->assertTrue(
            strpos($rpc2['body'], '<i4>-501</i4>') !== false,
            'rpc2 nested denial returns the XMLRPC -501 envelope',
        );
        $this->assertFullTranscript(
            'rpc2',
            $rpc2['state'],
            0,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            [],
        );
    }

    public function testBothDoorsPreserveOuterIdentityAfterLaterParameterFailure()
    {
        $xml = '<?xml version="1.0"?><methodCall><methodName>d.multicall2</methodName>'
            . '<params><param><value><string></string></value></param>'
            . '<param></param></params></methodCall>';

        $httprpc = $this->runEntrypoint('action', $xml, true);
        $this->assertHttp($httprpc, '403 Forbidden', 'text/xml; charset=UTF-8');
        $this->assertTrue(
            strpos($httprpc['body'], '<i4>-501</i4>') !== false,
            'httprpc returns XMLRPC -501 fault',
        );
        $this->assertTrue(
            strpos(
                $httprpc['body'],
                "The command 'd.multicall2' was rejected by this server.",
            ) !== false,
            'httprpc fault names normalized outer method d.multicall2',
        );
        $this->assertFullTranscript(
            'httprpc',
            $httprpc['state'],
            0,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            [['event' => 'response', 'door' => 'httprpc']],
        );

        $rpc2 = $this->runEntrypoint('rpc2', $xml, true);
        $this->assertHttp($rpc2, '403 Forbidden', 'text/xml;charset=UTF-8');
        $this->assertTrue(
            strpos($rpc2['body'], '<i4>-501</i4>') !== false,
            'rpc2 returns XMLRPC -501 fault',
        );
        $this->assertTrue(
            strpos(
                $rpc2['body'],
                "The command 'd.multicall2' was rejected by this server.",
            ) !== false,
            'rpc2 fault names normalized outer method d.multicall2',
        );
        $this->assertFullTranscript(
            'rpc2',
            $rpc2['state'],
            0,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            [],
        );
    }

    public function testBothDoorsSendOrdinaryPayloadOnceUntrusted()
    {
        $xml = $this->allowedXml();

        $httprpc = $this->runEntrypoint('action', $xml, true);
        $this->assertHttp($httprpc, '200 OK', 'text/xml; charset=UTF-8');
        $this->assertFullTranscript(
            'httprpc',
            $httprpc['state'],
            1,
            self::ORDINARY_PAYLOAD,
            self::ORDINARY_LENGTH,
            self::ORDINARY_SHA256,
            null,
            null,
            false,
            null,
            rSCGITransport::RESPONSE_BODY,
            [
                ['event' => 'send', 'door' => 'httprpc', 'trusted' => false, 'sends' => 1],
                ['event' => 'response', 'door' => 'httprpc'],
            ],
        );

        $rpc2 = $this->runEntrypoint('rpc2', $xml, true);
        $this->assertHttp($rpc2, '200 OK', 'text/xml;charset=UTF-8');
        $this->assertFullTranscript(
            'rpc2',
            $rpc2['state'],
            1,
            self::ORDINARY_PAYLOAD,
            self::ORDINARY_LENGTH,
            self::ORDINARY_SHA256,
            '127.0.0.1',
            1,
            false,
            ['timeout' => 30, 'transferTimeout' => null, 'maxResponseBytes' => null],
            rSCGITransport::RESPONSE_BODY,
            [
                ['event' => 'send', 'door' => 'rpc2', 'trusted' => false, 'sends' => 1],
            ],
        );
    }

    public function testBothDoorsSendCanonicalOwnedPayloadOnceTrusted()
    {
        $xml = $this->viewActionXml();

        $httprpc = $this->runEntrypoint('action', $xml, true);
        $this->assertHttp($httprpc, '200 OK', 'text/xml; charset=UTF-8');
        $this->assertFullTranscript(
            'httprpc',
            $httprpc['state'],
            1,
            self::CANONICAL_MULTICALL_PAYLOAD,
            self::CANONICAL_MULTICALL_LENGTH,
            self::CANONICAL_MULTICALL_SHA256,
            null,
            null,
            true,
            null,
            rSCGITransport::RESPONSE_BODY,
            [
                ['event' => 'send', 'door' => 'httprpc', 'trusted' => true, 'sends' => 1],
                ['event' => 'response', 'door' => 'httprpc'],
            ],
        );

        $rpc2 = $this->runEntrypoint('rpc2', $xml, true);
        $this->assertHttp($rpc2, '200 OK', 'text/xml;charset=UTF-8');
        $this->assertFullTranscript(
            'rpc2',
            $rpc2['state'],
            1,
            self::CANONICAL_MULTICALL_PAYLOAD,
            self::CANONICAL_MULTICALL_LENGTH,
            self::CANONICAL_MULTICALL_SHA256,
            '127.0.0.1',
            1,
            true,
            ['timeout' => 30, 'transferTimeout' => null, 'maxResponseBytes' => null],
            rSCGITransport::RESPONSE_BODY,
            [
                ['event' => 'send', 'door' => 'rpc2', 'trusted' => true, 'sends' => 1],
            ],
        );
    }

    public function testBothDoorsReturnNeutralStatusAfterOneTransportFailure()
    {
        $xml = $this->allowedXml();

        $httprpc = $this->runEntrypoint('action', $xml, true, 'false');
        $this->assertHttp(
            $httprpc,
            '500 Server Error',
            'text/html; charset=UTF-8',
            'Could not complete the rTorrent XMLRPC request.',
        );
        $this->assertFullTranscript(
            'httprpc',
            $httprpc['state'],
            1,
            self::ORDINARY_PAYLOAD,
            self::ORDINARY_LENGTH,
            self::ORDINARY_SHA256,
            null,
            null,
            false,
            null,
            rSCGITransport::RESPONSE_BODY,
            [
                ['event' => 'send', 'door' => 'httprpc', 'trusted' => false, 'sends' => 1],
                ['event' => 'response', 'door' => 'httprpc'],
            ],
        );

        $rpc2 = $this->runEntrypoint('rpc2', $xml, true, 'false');
        $this->assertHttp($rpc2, '502 Bad Gateway', 'text/xml;charset=UTF-8');
        $this->assertFullTranscript(
            'rpc2',
            $rpc2['state'],
            1,
            self::ORDINARY_PAYLOAD,
            self::ORDINARY_LENGTH,
            self::ORDINARY_SHA256,
            '127.0.0.1',
            1,
            false,
            ['timeout' => 30, 'transferTimeout' => null, 'maxResponseBytes' => null],
            rSCGITransport::RESPONSE_BODY,
            [
                ['event' => 'send', 'door' => 'rpc2', 'trusted' => false, 'sends' => 1],
            ],
        );
    }

    public function testBothDoorsLoggingDoesNotChangeTransport()
    {
        $dispositions = [
            'zero_call' => [
                'xml' => $this->deniedXml(),
                'send' => 'success',
                'sends' => 0,
                'payload' => null,
                'length' => null,
                'sha' => null,
                'trusted' => null,
                'httprpc_events' => [['event' => 'response', 'door' => 'httprpc']],
                'rpc2_events' => [],
                'httprpc_status' => '403 Forbidden',
                'httprpc_type' => 'text/xml; charset=UTF-8',
                'rpc2_status' => '403 Forbidden',
                'rpc2_type' => 'text/xml;charset=UTF-8',
            ],
            'ordinary_pass' => [
                'xml' => $this->allowedXml(),
                'send' => 'success',
                'sends' => 1,
                'payload' => self::ORDINARY_PAYLOAD,
                'length' => self::ORDINARY_LENGTH,
                'sha' => self::ORDINARY_SHA256,
                'trusted' => false,
                'httprpc_events' => [
                    ['event' => 'send', 'door' => 'httprpc', 'trusted' => false, 'sends' => 1],
                    ['event' => 'response', 'door' => 'httprpc'],
                ],
                'rpc2_events' => [
                    ['event' => 'send', 'door' => 'rpc2', 'trusted' => false, 'sends' => 1],
                ],
                'httprpc_status' => '200 OK',
                'httprpc_type' => 'text/xml; charset=UTF-8',
                'rpc2_status' => '200 OK',
                'rpc2_type' => 'text/xml;charset=UTF-8',
            ],
            'canonical_owned' => [
                'xml' => $this->viewActionXml(),
                'send' => 'success',
                'sends' => 1,
                'payload' => self::CANONICAL_MULTICALL_PAYLOAD,
                'length' => self::CANONICAL_MULTICALL_LENGTH,
                'sha' => self::CANONICAL_MULTICALL_SHA256,
                'trusted' => true,
                'httprpc_events' => [
                    ['event' => 'send', 'door' => 'httprpc', 'trusted' => true, 'sends' => 1],
                    ['event' => 'response', 'door' => 'httprpc'],
                ],
                'rpc2_events' => [
                    ['event' => 'send', 'door' => 'rpc2', 'trusted' => true, 'sends' => 1],
                ],
                'httprpc_status' => '200 OK',
                'httprpc_type' => 'text/xml; charset=UTF-8',
                'rpc2_status' => '200 OK',
                'rpc2_type' => 'text/xml;charset=UTF-8',
            ],
            'transport_failure' => [
                'xml' => $this->allowedXml(),
                'send' => 'false',
                'sends' => 1,
                'payload' => self::ORDINARY_PAYLOAD,
                'length' => self::ORDINARY_LENGTH,
                'sha' => self::ORDINARY_SHA256,
                'trusted' => false,
                'httprpc_events' => [
                    ['event' => 'send', 'door' => 'httprpc', 'trusted' => false, 'sends' => 1],
                    ['event' => 'response', 'door' => 'httprpc'],
                ],
                'rpc2_events' => [
                    ['event' => 'send', 'door' => 'rpc2', 'trusted' => false, 'sends' => 1],
                ],
                'httprpc_status' => '500 Server Error',
                'httprpc_type' => 'text/html; charset=UTF-8',
                'rpc2_status' => '502 Bad Gateway',
                'rpc2_type' => 'text/xml;charset=UTF-8',
            ],
        ];

        foreach ($dispositions as $name => $disp) {
            // httprpc: logged vs quiet
            // "Logged" also traces routine decisions, which $rpcLogCalls owns.
            $httprpcLogged = $this->runEntrypoint('action', $disp['xml'], true, $disp['send'], 'shipped', true);
            $httprpcQuiet = $this->runEntrypoint('action', $disp['xml'], false, $disp['send']);
            $this->assertHttp($httprpcLogged, $disp['httprpc_status'], $disp['httprpc_type']);
            $this->assertHttp($httprpcQuiet, $disp['httprpc_status'], $disp['httprpc_type']);
            $this->assertFullTranscript(
                'httprpc logged (' . $name . ')',
                $httprpcLogged['state'],
                $disp['sends'],
                $disp['payload'],
                $disp['length'],
                $disp['sha'],
                null,
                null,
                $disp['trusted'],
                null,
                ($disp['sends'] > 0 ? rSCGITransport::RESPONSE_BODY : null),
                $disp['httprpc_events'],
            );
            $this->assertFullTranscript(
                'httprpc quiet (' . $name . ')',
                $httprpcQuiet['state'],
                $disp['sends'],
                $disp['payload'],
                $disp['length'],
                $disp['sha'],
                null,
                null,
                $disp['trusted'],
                null,
                ($disp['sends'] > 0 ? rSCGITransport::RESPONSE_BODY : null),
                $disp['httprpc_events'],
            );
            $this->assertTranscriptsStrictlyIdentical('httprpc (' . $name . ')', $httprpcLogged['state'], $httprpcQuiet['state']);
            $this->assertTrue(
                count($httprpcLogged['state']['logs']) >= count($httprpcQuiet['state']['logs']),
                'httprpc (' . $name . ') logged has at least as many log entries',
            );
            if ($disp['sends'] > 0 && $disp['trusted']) {
                $this->assertTrue(
                    in_array('xmlrpc-proxy: trusted: d.multicall2 (3 params)', $httprpcLogged['state']['logs'], true),
                    'httprpc (' . $name . ') logged has proxy log',
                );
                $this->assertTrue(
                    !in_array('xmlrpc-proxy: trusted: d.multicall2 (3 params)', $httprpcQuiet['state']['logs'], true),
                    'httprpc (' . $name . ') quiet has no proxy log',
                );
            }

            // rpc2: logged vs quiet
            $rpc2Logged = $this->runEntrypoint('rpc2', $disp['xml'], true, $disp['send'], 'shipped', true);
            $rpc2Quiet = $this->runEntrypoint('rpc2', $disp['xml'], false, $disp['send']);
            $this->assertHttp($rpc2Logged, $disp['rpc2_status'], $disp['rpc2_type']);
            $this->assertHttp($rpc2Quiet, $disp['rpc2_status'], $disp['rpc2_type']);
            $rpc2Host = ($disp['sends'] > 0) ? '127.0.0.1' : null;
            $rpc2Port = ($disp['sends'] > 0) ? 1 : null;
            $rpc2Timeouts = ($disp['sends'] > 0) ? ['timeout' => 30, 'transferTimeout' => null, 'maxResponseBytes' => null] : null;
            $rpc2ResponseMode = ($disp['sends'] > 0) ? rSCGITransport::RESPONSE_BODY : null;
            $this->assertFullTranscript(
                'rpc2 logged (' . $name . ')',
                $rpc2Logged['state'],
                $disp['sends'],
                $disp['payload'],
                $disp['length'],
                $disp['sha'],
                $rpc2Host,
                $rpc2Port,
                $disp['trusted'],
                $rpc2Timeouts,
                $rpc2ResponseMode,
                $disp['rpc2_events'],
            );
            $this->assertFullTranscript(
                'rpc2 quiet (' . $name . ')',
                $rpc2Quiet['state'],
                $disp['sends'],
                $disp['payload'],
                $disp['length'],
                $disp['sha'],
                $rpc2Host,
                $rpc2Port,
                $disp['trusted'],
                $rpc2Timeouts,
                $rpc2ResponseMode,
                $disp['rpc2_events'],
            );
            $this->assertTranscriptsStrictlyIdentical('rpc2 (' . $name . ')', $rpc2Logged['state'], $rpc2Quiet['state']);
            $this->assertTrue($rpc2Quiet['rpc2logs'] === '', 'quiet rpc2 writes no diagnostic log');
            if ($disp['sends'] > 0 && $disp['trusted']) {
                $this->assertTrue(
                    strpos($rpc2Logged['rpc2logs'], 'trusted: d.multicall2 (3 params)') !== false,
                    'rpc2 (' . $name . ') logged records diagnostic',
                );
            }
        }
    }


    /**
     * "Stop all": what a client sends to act on a whole view. rtorrent refuses
     * d.stop to an untrusted caller, so a door that forwards this untrusted
     * answers a fault where the other door succeeds.
     */
    private function systemBatchXml($calls)
    {
        $members = '';
        foreach ($calls as $call) {
            $members .= '<value><struct><member><name>methodName</name><value><string>'
                . $call[0] . '</string></value></member><member><name>params</name>'
                . '<value><array><data>';
            foreach ($call[1] as $param) {
                $members .= '<value><string>' . $param . '</string></value>';
            }
            $members .= '</data></array></value></member></struct></value>';
        }
        return '<methodCall><methodName>system.multicall</methodName><params>'
            . '<param><value><array><data>' . $members . '</data></array></value></param>'
            . '</params></methodCall>';
    }

    private function viewActionXml()
    {
        return '<?xml version="1.0"?><methodCall><methodName>d.multicall2</methodName>'
            . '<params><param><value><string></string></value></param>'
            . '<param><value><string>default</string></value></param>'
            . '<param><value><string>d.stop=</string></value></param>'
            . '</params></methodCall>';
    }

    private function deniedXml()
    {
        return '<?xml version="1.0"?><methodCall><methodName>execute.capture</methodName>'
            . '<params><param><value><string></string></value></param></params></methodCall>';
    }

    private function allowedXml()
    {
        return '<?xml version="1.0"?><methodCall><methodName>system.client_version</methodName>'
            . '<params></params></methodCall>';
    }

    private function runUnreadable($door, $logging)
    {
        return ExpectedDiagnostics::expect(
            ['/^Warning: file_get_contents\((?:php:\/\/input)?\): failed to open stream: '
                . '("|&quot;)EntrypointUnreadableInput::stream_open\1 call failed /i'],
            function () use ($door, $logging) {
                return $this->runEntrypoint($door, 'unreadable', $logging);
            },
        );
    }

    private function runEntrypoint($door, $body, $logging, $send = 'success', $policy = 'shipped', $logCalls = false, $daemonVersion = '0.16.22', $cachedVersion = null, $requestHeaders = [], $sourceEdits = [])
    {
        $tree = sys_get_temp_dir() . '/rutorrent-entrypoint-' . uniqid('', true);
        $server = null;
        try {
            if (!mkdir($tree, 0700, true) && !is_dir($tree)) {
                throw new Exception('could not create entrypoint fixture tree');
            }
            $this->copyProductionTree($tree, $policy, $sourceEdits);
            $state = $tree . '/state.json';
            file_put_contents($state, json_encode([
                'sends' => 0, 'responses' => 0, 'logs' => [],
                'payload' => null, 'trusted' => null,
                'host' => null, 'port' => null,
                'payload_base64' => null, 'payload_sha256' => null, 'payload_length' => null,
                'timeouts' => null, 'response_mode' => null, 'events' => [],
            ]));
            $this->writeStubs($tree);

            $environment = [
                'XMLRPC_ENTRYPOINT_STATE' => $state,
                'XMLRPC_ENTRYPOINT_LOGGING' => $logging ? '1' : '0',
                'XMLRPC_ENTRYPOINT_LOG_CALLS' => $logCalls ? '1' : '0',
                'XMLRPC_ENTRYPOINT_SEND' => $send,
                'XMLRPC_ENTRYPOINT_VERSION' => $daemonVersion,
                'XMLRPC_ENTRYPOINT_CACHED_VERSION' => ($cachedVersion === null) ? $daemonVersion : $cachedVersion,
                'XMLRPC_ENTRYPOINT_UNREADABLE' => ($body === 'unreadable') ? '1' : '0',
            ];
            $server = TestHttpServer::start($tree, $environment, [
                '-d', 'auto_prepend_file=' . $tree . '/prepend.php', '-d', 'display_errors=0']);
            $response = $this->rawPost($server->port(), ($door === 'action')
                ? '/plugins/httprpc/action.php' : '/rpc2.php', ($body === 'unreadable') ? '' : $body, $requestHeaders);
            $decoded = json_decode(file_get_contents($state), true);
            if (!is_array($decoded)) {
                throw new Exception('copied entrypoint did not write readable state');
            }
            $response['state'] = $decoded;
            $response['policy_exists'] = is_file($tree . '/conf/xmlrpc_proxy.php');
            $response['rpc2logs'] = is_file($tree . '/rpc2.log')
                ? file_get_contents($tree . '/rpc2.log') : '';
            return $response;
        } finally {
            if ($server !== null) {
                $server->close();
            }
            TestTree::remove($tree);
        }
    }

    private function copyProductionTree($tree, $policy = 'shipped', $sourceEdits = [])
    {
        $files = [
            'plugins/httprpc/action.php',
            'plugins/httprpc/settingspolicy.php',
            'php/xmlrpc_path.php',
            'php/utility/urlhost.php',
            'php/utility/requests.php',
            'php/xmlrpc_proxy.php',
            'php/xmlrpc_proxy_native.php',
            'php/xmlrpc_proxy_policy.php',
            'php/environment.php',
            'rpc2.php',
        ];
        // Copy and byte-verify the shipped policy files before applying the
        // fixture's logging switch and restricted/empty lists below. The
        // unreadable variant chmods its copy to 0000; "none" omits both files.
        if ($policy !== 'none') {
            $files[] = 'conf/xmlrpc_proxy.php';
            $files[] = 'plugins/httprpc/conf.php';
        }
        foreach ($files as $relative) {
            $source = $this->sourceRoot . '/' . $relative;
            $target = $tree . '/' . $relative;
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true)) {
                throw new Exception('could not create copied source directory for ' . $relative);
            }
            if (!copy($source, $target) || (hash_file('sha256', $source) !== hash_file('sha256', $target))) {
                throw new Exception('could not byte-copy production source ' . $relative);
            }
        }
        // A case may weaken one layer of a copied file to show that the next
        // layer holds on its own. Each edit must apply exactly once, so a
        // renamed source line fails the case instead of testing nothing.
        foreach ($sourceEdits as $relative => $edits) {
            foreach ($edits as $search => $replace) {
                $text = file_get_contents($tree . '/' . $relative);
                if (substr_count($text, $search) !== 1
                    || file_put_contents($tree . '/' . $relative, str_replace($search, $replace, $text)) === false) {
                    throw new Exception('fixture edit does not apply exactly once to ' . $relative);
                }
            }
        }
        if ($policy !== 'none') {
            $file = $tree . '/conf/xmlrpc_proxy.php';
            // Explicit deployment overrides follow the byte-verified shipped policy.
            file_put_contents($file, "\n\$XMLRPCProxyLog = (getenv('XMLRPC_ENTRYPOINT_LOGGING') === '1');\n", FILE_APPEND);
            if ($policy === 'restricted' || $policy === 'empty') {
                file_put_contents($file, "\$XMLRPCProxySafeParams = " . ($policy === 'empty' ? 'array()' : "array('d.custom1.set')") . ";\n", FILE_APPEND);
            }
            if ($policy === 'off') {
                file_put_contents($file, "\$XMLRPCProxy = 'off';\n", FILE_APPEND);
            }
            if ($policy === 'null') {
                file_put_contents($file, "\$XMLRPCProxySafeParams = null;\n", FILE_APPEND);
            }
            if ($policy === 'plugin_null' || $policy === 'plugin_empty') {
                file_put_contents(
                    $tree . '/plugins/httprpc/conf.php',
                    $policy === 'plugin_null' ? "\$XMLRPCProxySafeParams = null;\n"
                        : "\$XMLRPCProxySafeParams = array();\n",
                    FILE_APPEND,
                );
            }
            if ($policy === 'unreadable' && !chmod($file, 0000)) {
                throw new Exception('could not make policy unreadable');
            }
            if ($policy === 'symlink') {
                file_put_contents($file, "\$XMLRPCProxySafeParams = array();\n", FILE_APPEND);
                $volume = $tree . '/config-volume';
                if (!mkdir($volume, 0700) || !rename($tree . '/conf', $volume . '/conf')
                    || !symlink($volume . '/conf', $tree . '/conf')) {
                    throw new Exception('could not model a symlinked conf volume');
                }
            }
        }

    }

    private function writeStubs($tree)
    {
        if (!is_dir($tree . '/conf')) {
            mkdir($tree . '/conf', 0700, true);
        }
        file_put_contents(
            $tree . '/php/scgitransport.php',
            <<<'PHP'
<?php
class rSCGITransport
{
	const RESPONSE_BODY = 'body';
	const RESPONSE_RAW = 'raw';

	public static function sendConfigured($payload, $trusted, $options = array(), &$failure = null, &$error = null)
	{
		global $scgi_host, $scgi_port, $rpcTimeOut, $rpcTransferTimeOut, $rpcMaxResponseBytes;
		return self::send($scgi_host, $scgi_port, $payload, $trusted, $options + array(
			'connectTimeout' => $rpcTimeOut ?? 30, 'transferTimeout' => $rpcTransferTimeOut,
			'maxResponseBytes' => $rpcMaxResponseBytes), $failure, $error);
	}

	public static function describeFailure($failure) { return $failure; }

	public static function send($host, $port, $payload, $trusted = false, $options = array(), &$failure = null, &$error = null)
	{
		$timeout = $options['connectTimeout'] ?? 30;
		$transferTimeout = $options['transferTimeout'] ?? null;
		$maxResponseBytes = $options['maxResponseBytes'] ?? null;
		$responseMode = $options['responseMode'] ?? self::RESPONSE_RAW;
		$path = getenv('XMLRPC_ENTRYPOINT_STATE');
		$state = json_decode(@file_get_contents($path), true);
		if(!is_array($state))
			$state = array('sends' => 0, 'responses' => 0, 'logs' => array(),
				'payload' => null, 'trusted' => null, 'host' => null, 'port' => null,
				'payload_base64' => null, 'payload_sha256' => null, 'payload_length' => null,
				'timeouts' => null, 'response_mode' => null, 'events' => array());

		if(strpos($payload, '<methodName>system.client_version</methodName>') !== false
			&& empty($state['version_probes']))
		{
			$state['version_probes'] = 1;
			file_put_contents($path, json_encode($state));
			return '<?xml version="1.0"?><methodResponse><params><param><value>'
				.'<string>'.htmlspecialchars(getenv('XMLRPC_ENTRYPOINT_VERSION'), ENT_NOQUOTES, 'UTF-8')
				.'</string></value></param></params></methodResponse>';
		}
		$state['sends']++;
		$state['host'] = $host;
		$state['port'] = $port;
		$state['payload'] = $payload;
		$state['payload_base64'] = base64_encode($payload);
		$state['payload_sha256'] = hash('sha256', $payload);
		$state['payload_length'] = strlen($payload);
		$state['trusted'] = (bool)$trusted;
		$state['timeouts'] = array('timeout' => $timeout, 'transferTimeout' => $transferTimeout, 'maxResponseBytes' => $maxResponseBytes);
		$state['response_mode'] = $responseMode;
		$state['events'][] = array('event' => 'send', 'door' => 'rpc2', 'trusted' => (bool)$trusted, 'sends' => $state['sends']);

		file_put_contents($path, json_encode($state));

		if(getenv('XMLRPC_ENTRYPOINT_SEND') === 'false')
		{
			$failure = 'transport connection failed';
			return null;
		}

		$send = getenv('XMLRPC_ENTRYPOINT_SEND');
		if(!$trusted && ($send === 'untrusted-refused' || ($send === 'socket-refused'
			&& strpos($payload, '<methodName>system.sockets.') !== false)))
			return '<?xml version="1.0"?><methodResponse><fault><value><struct><member><name>faultCode</name><value><i4>-507</i4></value></member><member><name>faultString</name><value><string>Command refused</string></value></member></struct></value></fault></methodResponse>';
		return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<methodResponse><params><param><value><string>SCGI-REPLY</string></value></param></params></methodResponse>";
	}
}
PHP,
        );
        file_put_contents(
            $tree . '/php/xmlrpc.php',
            <<<'PHP'
<?php
// The real xmlrpc.php loads util.php, which bootstraps conf/config.php.
require_once(dirname(__FILE__).'/../conf/config.php');
require_once(dirname(__FILE__).'/scgitransport.php');
function entrypoint_state($key, $value = null)
{
	$path = getenv('XMLRPC_ENTRYPOINT_STATE');
	$state = json_decode(@file_get_contents($path), true);
	if(!is_array($state))
		$state = array('sends' => 0, 'responses' => 0, 'logs' => array(),
			'payload' => null, 'trusted' => null, 'host' => null, 'port' => null,
			'payload_base64' => null, 'payload_sha256' => null, 'payload_length' => null,
			'timeouts' => null, 'response_mode' => null, 'events' => array());
	if($key === 'log')
	{
		$state['logs'][] = $value;
	}
	elseif($key === 'send')
	{
		$state['sends']++;
		$state['host'] = null;
		$state['port'] = null;
		$state['payload'] = $value[0];
		$state['payload_base64'] = base64_encode($value[0]);
		$state['payload_sha256'] = hash('sha256', $value[0]);
		$state['payload_length'] = strlen($value[0]);
		$state['trusted'] = (bool)$value[1];
		$state['timeouts'] = null;
		$state['response_mode'] = $value[2];
		$state['events'][] = array('event' => 'send', 'door' => 'httprpc', 'trusted' => (bool)$value[1], 'sends' => $state['sends']);
	}
	elseif($key === 'response')
	{
		$state['responses']++;
		$state['events'][] = array('event' => 'response', 'door' => 'httprpc');
	}
	file_put_contents($path, json_encode($state));
}
class FileUtil
{
	public static function getPluginConf($plugin)
	{
		// Production evaluates the plugin's own conf file here. The logging
		// setting is appended after it, which is where a deployment's own
		// override lands too.
		$conf = dirname(__FILE__) . '/../plugins/' . $plugin . '/conf.php';
		return (is_file($conf) ? 'require("' . $conf . '");' : '')
			. '$XMLRPCProxyLog = '
			. ((getenv('XMLRPC_ENTRYPOINT_LOGGING') === '1') ? 'true' : 'false') . ';';
	}
	public static function toLog($message) { entrypoint_state('log', $message); }
}
class rTorrentSettings
{
	public $iVersion = 0x1016;
	public $aliases = array();
	public static function get()
	{
		static $self = null;
		if($self === null)
		{
			$self = new self();
			if(getenv('XMLRPC_ENTRYPOINT_CACHED_VERSION') === '0.9.8')
				$self->iVersion = 0x0908;
		}
		return $self;
	}
}
class rXMLRPCRequest
{
	public static function send($payload, $trusted, &$failure = null, $responseMode = rSCGITransport::RESPONSE_RAW)
	{
		$failure = null;
		$statePath = getenv('XMLRPC_ENTRYPOINT_STATE');
		$state = json_decode(@file_get_contents($statePath), true);
		if(strpos($payload, '<methodName>system.client_version</methodName>') !== false
			&& empty($state['version_probes']))
		{
			$state['version_probes'] = 1;
			file_put_contents($statePath, json_encode($state));
			return "HTTP/1.1 200 OK\r\nContent-Type: text/xml\r\n\r\n"
				.'<?xml version="1.0"?><methodResponse><params><param><value><string>'
				.htmlspecialchars(getenv('XMLRPC_ENTRYPOINT_VERSION'), ENT_NOQUOTES, 'UTF-8')
				.'</string></value></param></params></methodResponse>';
		}
		entrypoint_state('send', array($payload, $trusted, $responseMode));
		$send = getenv('XMLRPC_ENTRYPOINT_SEND');
		if($send === 'false' || $send === 'closed-before-headers')
		{
			$failure = ($send === 'false') ? 'connect-failed' : $send;
			return false;
		}
		if(!$trusted && ($send === 'untrusted-refused' || ($send === 'socket-refused'
			&& strpos($payload, '<methodName>system.sockets.') !== false)))
			return (($responseMode === rSCGITransport::RESPONSE_BODY) ? '' : 'HTTP/1.1 200 OK'."\r\n".'Content-Type: text/xml'."\r\n\r\n").'<?xml version="1.0"?><methodResponse><fault><value><struct><member><name>faultCode</name><value><i4>-507</i4></value></member><member><name>faultString</name><value><string>Command refused</string></value></member></struct></value></fault></methodResponse>';
		return (($responseMode === rSCGITransport::RESPONSE_BODY) ? '' : "HTTP/1.1 200 OK\r\nContent-Type: text/xml\r\n\r\n")."<?xml version=\"1.0\"?>\n<methodResponse><params><param><value><string>SCGI-REPLY</string></value></param></params></methodResponse>";
	}
}
class CachedEcho
{
	public static function send($body, $type)
	{
		header('Content-Type: ' . $type . '; charset=UTF-8', true);
		entrypoint_state('response');
		echo $body;
		exit;
	}
}
class JSON { public static function safeEncode($value) { return json_encode($value); } }
PHP,
        );
        file_put_contents($tree . '/plugins/httprpc/rpccache.php', "<?php\n");
        file_put_contents(
            $tree . '/conf/config.php',
            <<<'PHP'
<?php
// A real directory rather than "/": the shipped policy leaves
// $XMLRPCProxyAllowRootDirectory false, and rpc2.php refuses to serve at all
// while the boundary is one that confines nothing.
$XMLRPCProxyLog = (getenv('XMLRPC_ENTRYPOINT_LOGGING') === '1');
$rpcLogCalls = (getenv('XMLRPC_ENTRYPOINT_LOG_CALLS') === '1');
$topDirectory = realpath(dirname(__FILE__) . '/..');
$log_file = dirname(__FILE__) . '/../rpc2.log';
$scgi_host = '127.0.0.1';
$scgi_port = 1;
PHP,
        );
        file_put_contents(
            $tree . '/prepend.php',
            <<<'PHP'
<?php
$_SERVER['RUTORRENT_XMLRPC_ENDPOINT'] = 'on';
if(getenv('XMLRPC_ENTRYPOINT_UNREADABLE') === '1')
{
	class EntrypointUnreadableInput
	{
		public $context;
		public function stream_open($path, $mode, $options, &$openedPath) { return false; }
	}
	stream_wrapper_unregister('php');
	stream_wrapper_register('php', 'EntrypointUnreadableInput');
}
PHP,
        );
    }



    private function rawPost($port, $path, $body, $headers = [])
    {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 2);
        if ($socket === false) {
            throw new Exception('could not connect raw HTTP client: ' . $error);
        }
        $request = "POST " . $path . " HTTP/1.1\r\nHost: 127.0.0.1\r\n";
        $headers = array_merge(['Content-Type' => 'text/xml'], $headers);
        foreach ($headers as $name => $value) {
            $request .= $name . ': ' . $value . "\r\n";
        }
        $request .= 'Content-Length: ' . strlen($body)
            . "\r\nConnection: close\r\n\r\n" . $body;
        if (fwrite($socket, $request) === false) {
            throw new Exception('could not write raw HTTP request');
        }
        $raw = stream_get_contents($socket);
        fclose($socket);
        if ($raw === false || strpos($raw, "\r\n\r\n") === false) {
            throw new Exception('copied entrypoint returned no complete HTTP response');
        }
        list($headerBlock, $responseBody) = explode("\r\n\r\n", $raw, 2);
        $headers = explode("\r\n", $headerBlock);
        $status = array_shift($headers);
        $values = [];
        foreach ($headers as $header) {
            $position = strpos($header, ':');
            if ($position !== false) {
                $values[strtolower(trim(substr($header, 0, $position)))] = trim(substr($header, $position + 1));
            }
        }
        return ['status' => $status, 'headers' => $values, 'body' => $responseBody];
    }

    private function assertHttp($result, $status, $type, $body = null)
    {
        $this->assertTrue(
            strpos($result['status'], $status) !== false,
            'HTTP status is ' . $status,
        );
        $this->assertEquals($type, isset($result['headers']['content-type'])
            ? $result['headers']['content-type'] : null, 'HTTP content type is ' . $type);
        if ($body !== null) {
            $this->assertEquals($body, $result['body'], 'HTTP body is exact');
        }
    }

    private function assertFullTranscript($door, array $state, $expectedSends, $expectedPayload, $expectedLength, $expectedSha, $expectedHost, $expectedPort, $expectedTrusted, $expectedTimeouts, $expectedResponseMode, array $expectedEvents)
    {
        $this->assertSameStrict($expectedSends, $state['sends'], $door . ' call count');
        $this->assertSameStrict($expectedPayload, $state['payload'], $door . ' request bytes');
        $this->assertSameStrict($expectedLength, $state['payload_length'], $door . ' byte length');
        $this->assertSameStrict($expectedSha, $state['payload_sha256'], $door . ' SHA-256');
        $this->assertSameStrict($expectedHost, $state['host'], $door . ' host');
        $this->assertSameStrict($expectedPort, $state['port'], $door . ' port');
        $this->assertSameStrict($expectedTrusted, $state['trusted'], $door . ' trusted mode');
        $this->assertSameStrict($expectedTimeouts, $state['timeouts'], $door . ' timeouts');
        $this->assertSameStrict($expectedResponseMode, $state['response_mode'], $door . ' response mode');
        $this->assertSameStrict($expectedEvents, $state['events'], $door . ' event array');
    }

    private function assertSameStrict($expected, $actual, $message)
    {
        $this->assertTrue($expected === $actual, $message . ' (expected ' . json_encode($expected) . ', got ' . json_encode($actual) . ')');
    }

    private function assertTranscriptsStrictlyIdentical($prefix, array $a, array $b)
    {
        $this->assertSameStrict($a['sends'], $b['sends'], $prefix . ' identical sends');
        $this->assertSameStrict($a['payload'], $b['payload'], $prefix . ' identical payload');
        $this->assertSameStrict($a['payload_length'], $b['payload_length'], $prefix . ' identical payload_length');
        $this->assertSameStrict($a['payload_sha256'], $b['payload_sha256'], $prefix . ' identical payload_sha256');
        $this->assertSameStrict($a['host'], $b['host'], $prefix . ' identical host');
        $this->assertSameStrict($a['port'], $b['port'], $prefix . ' identical port');
        $this->assertSameStrict($a['trusted'], $b['trusted'], $prefix . ' identical trusted');
        $this->assertSameStrict($a['timeouts'], $b['timeouts'], $prefix . ' identical timeouts');
        $this->assertSameStrict($a['response_mode'], $b['response_mode'], $prefix . ' identical response_mode');
        $this->assertSameStrict($a['events'], $b['events'], $prefix . ' identical events');
    }

    /** The faultString of an XML-RPC fault body, or null. */
    private function faultString($body)
    {
        $document = new DOMDocument();
        if (!is_string($body) || $body === '' || !@$document->loadXML($body, LIBXML_NONET)) {
            return null;
        }
        $nodes = (new DOMXPath($document))->query(
            '/methodResponse/fault/value/struct/member[name="faultString"]/value/string',
        );
        return ($nodes !== false && $nodes->length === 1) ? $nodes->item(0)->textContent : null;
    }

    private function assertRpc2Log($result, $expected, $message)
    {
        preg_match_all(
            '/^\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2} rpc2: (.*)$/m',
            $result['rpc2logs'],
            $lines,
        );
        $this->assertTrue(in_array($expected, $lines[1], true), $message);
    }

}
