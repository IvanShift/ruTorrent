<?php

require_once(__DIR__ . '/RPC2EndpointFixture.php');

/** Form and JSON dispatch to the bundled gateway or a third-party plugin. */
class RPCDispatchTest extends RPC2EndpointFixture
{
    protected const ENABLE_GATEWAYS = true;
    private const JSON_LIST = '{"mode":"list","cid":"1234","hash":["' . self::HASH . '","AB&C=D"],'
        . '"s":["throttle"],"v":[2],"cmd":["d.get_custom=x y","d.get_throttle_name="]}';
    private const FORM_LIST = 'mode=list&cid=1234&hash=' . self::HASH . '&hash=AB%26C%3DD&s=throttle&v=2'
        . '&cmd=d.get_custom%3Dx%20y&cmd=d.get_throttle_name%3D';
    private const FORM = 'application/x-www-form-urlencoded';
    private const SET_DIRECTORY = 'mode=setsettings&s=sdirectory&v=/profile';
    private const DISABLED = 'RPC gateway requests are disabled. Set $XMLRPCEndpointGateways = true in conf/config.php to enable them.';

    public function testGatewayWritesNeedAnExplicitServerOptIn()
    {
        foreach ([false, true] as $ownURL) {
            $headers = $ownURL ? [$this->basic()] : [];
            foreach ([
                [self::FORM, self::SET_DIRECTORY, ''],
                ['application/json', '{"mode":"setsettings","s":"sdirectory","v":"/profile"}', 'unset($XMLRPCEndpointGateways);'],
                [self::FORM, self::SET_DIRECTORY, '$XMLRPCEndpointGateways = "false";'],
            ] as list($type, $body, $local)) {
                $policy = ['gateways' => false, 'local' => $local, 'proxy' => '$XMLRPCProxyLog = false;',
                    'profile' => '$XMLRPCEndpointGateways = true;'];
                $result = $this->request(['httprpc'], $ownURL, !$ownURL, $headers, $type, $body, 'POST', true, $policy);
                $this->assertGatewayRefusal($result, '403 Forbidden', self::DISABLED);
                $this->assertEquals(1, substr_count($result['log'], self::DISABLED), 'one refusal even with proxy logging off');
            }
            $allowed = $this->request(['httprpc'], $ownURL, !$ownURL, $headers, self::FORM, self::SET_DIRECTORY, 'POST', true);
            $this->assertStatus($allowed, '200 OK');
            $this->assertTrue(in_array('directory.default.set', $allowed['calls'], true), 'the opted-in form reaches the trusted setter');
        }
    }

    public function testGatewayRefusalUsesThePhpLogOnlyIfTheWriteFails()
    {
        foreach ([
            ['', ''],
            ['', '$log_file = __DIR__;'],
            ['file_put_contents', ''],
            ['function_exists,rtrim', '$log_file = "";'],
            ['error_log', '$log_file = "";'],
            ['', '$log_file = "invalid\0path";'],
        ] as list($disable, $local)) {
            // Point both sinks at one file before breaking either to detect duplicates.
            $policy = ['gateways' => false, 'disable' => $disable,
                'local' => 'ini_set("error_log", $log_file); ' . $local];
            $result = $this->request(['echo'], false, true, [], self::FORM, self::FORM_LIST, 'POST', false, $policy);
            $this->assertGatewayRefusal($result, '403 Forbidden', self::DISABLED);
            $this->assertEquals($disable === 'error_log' ? 0 : 1, substr_count($result['log'], self::DISABLED), 'one refusal per available log');
        }
    }

    public function testEndpointRefusalsPrecedeEvenAnEnabledGateway()
    {
        foreach ([
            [['proxy' => '$XMLRPCProxy = "off";'],
                '403 Forbidden', 'proxy disabled', '$XMLRPCProxy', 'mode=setsettings&s=shttp_proxy&v=proxy.invalid'],
            [['proxy' => '$XMLRPCProxy = "typo";'],
                '403 Forbidden', 'proxy disabled', '$XMLRPCProxy', self::SET_DIRECTORY],
            [['local' => '$topDirectory = "/";'],
                '503 Service Unavailable', '$topDirectory', '$topDirectory', self::SET_DIRECTORY],
            [['proxy' => '$XMLRPCProxySafeParams = null; $XMLRPCProxyLog = false;'],
                '503 Service Unavailable', 'XMLRPCProxySafeParams', 'XMLRPCProxySafeParams', self::SET_DIRECTORY],
        ] as list($policy, $status, $reason, $key, $form)) {
            foreach ([true, false] as $ownURL) {
                foreach ([self::FORM => $form, 'application/json' => '{"mode":"list"}'] as $type => $body) {
                    $result = $this->request(['httprpc'], $ownURL, !$ownURL, $ownURL ? [$this->basic()] : [], $type, $body, 'POST', true, $policy);
                    $this->assertStatus($result, $status);
                    $this->assertTrue(strpos(json_decode($result['body'], true)['error'] ?? '', $key) !== false, 'the JSON refusal names ' . $key);
                    $this->assertTrue(strpos($result['log'], $reason) !== false, 'the log identifies ' . $reason);
                    $this->assertEquals([], $result['calls'], $reason . ' prevents every daemon call');
                }
            }
        }
    }

    public function testTheDirectoryPrerequisiteIsIndependentOfGatewayOptIn()
    {
        $policy = ['gateways' => false, 'local' => '$topDirectory = "";'];
        $result = $this->request(['echo'], false, true, [], self::FORM, self::FORM_LIST, 'POST', false, $policy);
        $this->assertStatus($result, '503 Service Unavailable');
        $this->assertEquals(0, $result['runs'], 'a missing root is reported before gateway selection');

        $policy = ['local' => '$topDirectory = "/";', 'proxy' => '$XMLRPCProxyAllowRootDirectory = true;'];
        $result = $this->request(['echo'], false, true, [], self::FORM, self::FORM_LIST, 'POST', false, $policy);
        $this->assertStatus($result, '200 OK');
        $this->assertEquals(1, $result['runs'], 'the operator can explicitly allow the root');
    }

    public function testAFormIsHandedToTheGatewayAsPosted()
    {
        $result = $this->request(['echo'], true, false, [$this->basic()], 'application/x-www-form-urlencoded', self::FORM_LIST);
        $this->assertStatus($result, '200 OK');
        $answer = $this->echoed($result);
        $this->assertEquals(self::FORM_LIST, $answer['raw'], 'the gateway reads the body as sent');
        $this->assertEquals(self::FORM_LIST, $result['input'], 'and so does php://input');
        $this->assertEquals('list', $answer['post']['mode'] ?? null, '$_POST is the form');
        $this->assertEquals('d.get_throttle_name=', $answer['request']['cmd'] ?? null, '$_REQUEST too');
        $this->assertEquals('echo', $answer['directory'], 'it runs from its own directory');
        $this->assertEquals(1, $result['runs'], 'once');
    }

    public function testAJsonRequestIsHandedToTheGatewayAsTheSameForm()
    {
        $json = $this->request(['echo'], true, false, [$this->basic()], 'application/json; charset=UTF-8', self::JSON_LIST);
        $form = $this->request(['echo'], true, false, [$this->basic()], 'application/x-www-form-urlencoded', self::FORM_LIST);
        $this->assertStatus($json, '200 OK');
        $this->assertEquals($form['body'], $json['body'], 'the gateway answers exactly as for the form, and the answer is passed on as written');
        $this->assertEquals(self::JSON_LIST, $json['input'], 'php://input retains the original JSON');
        $answer = $this->echoed($json);
        $this->assertEquals(self::FORM_LIST, $answer['raw'], 'every field, in a form\'s order, encoded as a form encodes it');
        $this->assertEquals('application/x-www-form-urlencoded', $answer['type'], 'declared as a form');
        $this->assertEquals(
            ['mode' => 'list', 'cid' => '1234', 'hash' => 'AB&C=D', 's' => 'throttle', 'v' => '2', 'cmd' => 'd.get_throttle_name='],
            $answer['post'],
            '$_POST is what PHP makes of that form',
        );
        $this->assertEquals($answer['post'], $answer['request'], '$_REQUEST too');

        $single = $this->echoed($this->request(['echo'], true, false, [$this->basic()], 'application/json', '{"hash":"' . self::HASH . '","mode":"stop"}'));
        $this->assertEquals('mode=stop&hash=' . self::HASH, $single['raw'], 'a single value stands for a list of one');
    }

    public function testTheOptionalListAndFileFlagsReachTheGateway()
    {
        $request = $this->request(['echo'], false, true, [], 'application/json', '{"mode":"list","nomsg":1,"names":"0"}');
        $answer = $this->echoed($request);
        $this->assertEquals('mode=list&nomsg=1&names=0', $answer['raw']);
        $this->assertEquals(['mode' => 'list', 'nomsg' => '1', 'names' => '0'], $answer['post']);
    }

    public function testAJsonRequestThatIsNotAGatewayRequestIsRefused()
    {
        foreach ([
            '[1,2]' => 'A JSON gateway request is an object.',
            'not json' => 'A JSON gateway request is an object.',
            '{"mode":"list","method":"execute.capture"}' => 'A JSON gateway request has no field method.',
            '{"mode":["list","stop"]}' => 'The JSON field mode is a single value.',
            '{"mode":"list","hash":{"a":"b"}}' => 'The JSON field hash is a value or a list of values.',
            '{"mode":"list","cmd":[["d.name="]]}' => 'The JSON field cmd holds strings or numbers.',
            '{"mode":"list","cid":true}' => 'The JSON field cid holds strings or numbers.',
            '{"mode":"list","nomsg":[1]}' => 'The JSON field nomsg is a single value.',
            '{"mode":"fls","names":[1]}' => 'The JSON field names is a single value.',
            '{"cid":"1"}' => 'A gateway request names a mode.',
        ] as $body => $error) {
            $result = $this->request(['echo'], true, false, [$this->basic()], 'application/json', $body);
            $this->assertStatus($result, '400 Bad Request');
            $this->assertEquals(['error' => $error], json_decode($result['body'], true), $body . ' is refused: ' . $result['body']);
            $this->assertEquals(0, $result['runs'], $body . ' does not reach the gateway');
        }
        $form = $this->request(['echo'], true, false, [$this->basic()], 'application/x-www-form-urlencoded', 'cid=1');
        $this->assertStatus($form, '400 Bad Request');
        $this->assertEquals(0, $form['runs'], 'nor does a form without a mode');
    }

    public function testThereMustBeExactlyOneGateway()
    {
        foreach ([[], ['echo', 'httprpc']] as $enabled) {
            foreach (['application/x-www-form-urlencoded' => 'mode=list', 'application/json' => '{"mode":"list"}'] as $type => $body) {
                $result = $this->request($enabled, true, false, [$this->basic()], $type, $body);
                $what = count($enabled) . ' gateways, ' . $type;
                $this->assertStatus($result, '503 Service Unavailable');
                $this->assertEquals(
                    ['error' => count($enabled)
                        ? 'RPC gateway plugins echo and httprpc are both enabled; enable exactly one in conf/plugins.ini.'
                        : 'No RPC gateway plugin is enabled; enable exactly one in conf/plugins.ini.'],
                    json_decode($result['body'], true),
                    $what . ': the answer says why',
                );
                $this->assertTrue(strpos($result['log'], json_decode($result['body'], true)['error'] ?? '?') !== false, $what . ': and so does the log');
                $this->assertEquals(0, $result['runs'], $what . ': no gateway runs');
                $this->assertEquals([], $result['calls'], $what . ': nothing reaches rTorrent');
            }
            // XMLRPC needs no gateway.
            $this->assertServedXML($this->request($enabled, true, false, [$this->basic()]), count($enabled) . ' gateways, XMLRPC');
        }
    }

    public function testAMissingActionIsReportedToBothCallerAndOperator()
    {
        $result = $this->request(['missing'], true, false, [$this->basic()], 'application/json', '{"mode":"list"}');
        $error = 'The RPC gateway plugin missing has no action.php.';
        $this->assertStatus($result, '503 Service Unavailable');
        $this->assertEquals(['error' => $error], json_decode($result['body'], true));
        $this->assertTrue(strpos($result['log'], $error) !== false, 'the log names the missing action');
        $this->assertEquals([], $result['calls'], 'no fallback to raw XMLRPC');
    }

    public function testAtItsOwnURLACookieAloneIsRefused()
    {
        foreach (['application/x-www-form-urlencoded' => 'mode=list', 'application/json' => '{"mode":"list"}'] as $type => $body) {
            $cookie = $this->request(['echo'], true, false, ['Cookie: session=1'], $type, $body);
            $this->assertStatus($cookie, '403 Forbidden');
            $this->assertEquals(
                ['error' => 'A cookie alone does not authorise requests here: '
                    . 'send HTTP credentials, or the X-Requested-With header from a script on this site.'],
                json_decode($cookie['body'], true),
                $type . ': the gateway refusal stays JSON',
            );
            $this->assertTrue(strpos($cookie['log'], 'refused at its own URL: a cookie') !== false, 'cookie refusal is logged');
            $this->assertEquals(null, $cookie['headers']['www-authenticate'] ?? null, $type . ': a cookie alone gets no prompt');
            $this->assertEquals(0, $cookie['runs'], $type . ': a cookie alone does not reach the gateway');

            $none = $this->request(['echo'], true, false, [], $type, $body);
            $this->assertStatus($none, '401 Unauthorized');
            $this->assertEquals(['error' => 'Requests here need HTTP credentials.'], json_decode($none['body'], true));
            $this->assertEquals(
                'Basic realm="ruTorrent XMLRPC", charset="UTF-8"',
                $none['headers']['www-authenticate'] ?? null,
                $type . ': a client without credentials is asked for them',
            );
            $page = $this->request(['echo'], true, false, ['Accept: text/html'], $type, $body);
            $this->assertStatus($page, '401 Unauthorized');
            $this->assertEquals(null, $page['headers']['www-authenticate'] ?? null, $type . ': a browser navigation gets no prompt');
            $this->assertEquals(0, $none['runs'] + $page['runs'], $type . ': neither reaches the gateway');

            $script = $this->request(['echo'], true, false, ['Cookie: session=1', 'X-Requested-With: xmlhttprequest',
                'Origin: http://127.0.0.1'], $type, $body);
            $this->assertStatus($script, '200 OK');
            $this->assertEquals(1, $script['runs'], $type . ': the page\'s own script, with the cookie, is served');
        }
    }

    public function testARequestFromAnotherSiteIsRefused()
    {
        // What a page on another site can make a logged-in browser send.
        foreach ([true, false] as $ownURL) {
            $where = $ownURL ? 'own URL' : 'operator location';
            foreach ([
                ['application/x-www-form-urlencoded', 'mode=list', ['Origin: https://elsewhere.example', 'Cookie: session=1', $this->basic()]],
                ['application/x-www-form-urlencoded', 'mode=list', ['Origin: null', 'Cookie: session=1', $this->basic()]],
                ['application/x-www-form-urlencoded', 'mode=list', ['Origin: null', 'Referer: http://127.0.0.1/', $this->basic()]],
                ['application/x-www-form-urlencoded', 'mode=list', ['Sec-Fetch-Site: cross-site', $this->basic()]],
                ['application/json', '{"mode":"list"}', ['Origin: http://127.0.0.1:1234', $this->basic()]],
                ['application/x-www-form-urlencoded', 'mode=list', ['Referer: https://elsewhere.example/page', 'Cookie: session=1', $this->basic()]],
                ['application/json', '{"mode":"list"}', ['Origin: https://elsewhere.example', 'Cookie: session=1', 'X-Requested-With: XMLHttpRequest']],
            ] as list($type, $body, $headers)) {
                $result = $this->request(['echo'], $ownURL, !$ownURL, $headers, $type, $body);
                $this->assertStatus($result, '403 Forbidden');
                $this->assertEquals(0, $result['runs'], $where . ', ' . $type . ' from ' . $headers[0] . ': the gateway does not run');
                $this->assertTrue(strpos($result['log'], 'from another site') !== false, $where . ': the refusal is logged');
            }
            // A form's text/plain body is no gateway request; at the own URL
            // it is refused as XMLRPC is refused there.
            $plain = $this->request(
                ['echo'],
                $ownURL,
                !$ownURL,
                ['Origin: https://elsewhere.example', 'Cookie: session=1', $this->basic()],
                'text/plain',
                'mode=list',
            );
            $this->assertEquals(0, $plain['runs'], $where . ': a text/plain form does not reach the gateway');
            if ($ownURL) {
                $this->assertStatus($plain, '415 Unsupported Media Type');
            }
        }
    }

    public function testMethodAndOriginRefusalsStayJsonWithCsrfEnabled()
    {
        foreach ([['local' => '$enableCSRFCheck = true;'], ['env' => ['RU_HTTP_AUTH' => 'true']]] as $policy) {
            $post = $this->fromPanel($policy);
            $this->assertGatewayRefusal($post, '403 Forbidden', 'Gateway requests are not accepted from another site.');
            $this->assertTrue(strpos($post['log'], 'from another site') !== false, 'the early refusal is logged');

            $put = $this->fromPanel($policy, 'PUT');
            $this->assertGatewayRefusal($put, '405 Method Not Allowed', 'Gateway requests are POSTed.');
            $this->assertEquals('POST', $put['headers']['allow'] ?? null, 'the response advertises POST');
        }
    }

    public function testGatewayOriginChecksRespectServerAndProfilePolicy()
    {
        $grant = '$trustedOrigins = ["https://panel.example:8443"];';
        $enabled = '$enableCSRFCheck = true;';
        foreach ([
            ['local' => $enabled . $grant],
            ['local' => $enabled . '$enabledOrigins = ["panel.example"];'],
            ['profile' => $grant],
        ] as $policy) {
            $result = $this->fromPanel($policy);
            $this->assertStatus($result, '200 OK');
            $this->assertEquals(1, $result['runs'], 'an approved origin reaches the gateway once');
        }

        $server = $this->fromPanel([
            'env' => ['RU_HTTP_AUTH' => 'true', 'RU_TRUSTED_ORIGINS' => 'https://panel.example:8443'],
            'profile' => '$enableCSRFCheck = false; $trustedOrigins = [];',
        ]);
        $this->assertStatus($server, '200 OK');
        $this->assertTrue($this->echoed($server)['csrf'], 'the server still enforces CSRF after the profile');

        foreach ([
            ['local' => $enabled, 'profile' => $grant],
            ['local' => $enabled . $grant, 'profile' => '$trustedOrigins = [];'],
        ] as $policy) {
            $this->assertGatewayRefusal($this->fromPanel($policy), '403 Forbidden', 'Gateway requests are not accepted from another site.');
        }
    }

    public function testTheOperatorLocationServesGatewayRequestsAsItServesXMLRPC()
    {
        // The location that sets RUTORRENT_XMLRPC_ENDPOINT vouches for the
        // caller, as it does for XMLRPC: no credential is asked for here.
        $form = $this->request(['echo'], false, true, [], 'application/x-www-form-urlencoded', self::FORM_LIST);
        $this->assertStatus($form, '200 OK');
        $this->assertEquals(self::FORM_LIST, $this->echoed($form)['raw'], 'a form is handed on');
        $json = $this->request(['echo'], false, true, [], 'application/json', self::JSON_LIST);
        $this->assertEquals($form['body'], $json['body'], 'and JSON as the same form');

        foreach (['text/xml', 'application/xml'] as $type) {
            $this->assertServedXML($this->request(['echo'], false, true, [], $type), 'XMLRPC declared ' . $type);
        }
        foreach (['text/plain', 'application/x-www-form-urlencoded', 'application/json'] as $type) {
            $wrong = $this->request(['echo'], false, true, [], $type);
            $this->assertStatus($wrong, '415 Unsupported Media Type');
            $this->assertEquals([], $wrong['calls'], $type . ' cannot carry XML to the daemon');
            $this->assertEquals(0, $wrong['runs'], $type . ' cannot carry XML to the gateway');
        }
        // And with the switch off, the own URL stays shut to all of it.
        $shut = $this->request(['echo'], false, false, [$this->basic()], 'application/json', self::JSON_LIST);
        $this->assertStatus($shut, '404 Not Found');
        $this->assertEquals(0, $shut['runs'], 'the own URL, switched off, runs no gateway');
    }

    public function testAGatewayRequestIsAPost()
    {
        $result = $this->request(['echo'], true, false, [$this->basic()], 'application/x-www-form-urlencoded', 'mode=list', 'GET');
        $this->assertStatus($result, '405 Method Not Allowed');
        $this->assertEquals(0, $result['runs'], 'the gateway does not run');
    }

    public function testHttprpcAnswersAListThroughIt()
    {
        foreach ([[true, false, [$this->basic()]], [false, true, []]] as list($ownURL, $operator, $headers)) {
            foreach (['application/x-www-form-urlencoded' => 'mode=list&cid=0', 'application/json' => '{"mode":"list","cid":0}'] as $type => $body) {
                $what = ($ownURL ? 'own URL' : 'operator location') . ', ' . $type;
                $result = $this->request(['httprpc'], $ownURL, $operator, $headers, $type, $body, 'POST', true);
                $this->assertStatus($result, '200 OK');
                $list = json_decode($result['body'], true);
                $this->assertTrue(is_array($list) && isset($list['t'][self::HASH]), $what . ': httprpc lists the torrent: ' . substr($result['body'], 0, 200));
                $this->assertTrue(
                    in_array('d.multicall2', $result['calls'], true) || in_array('d.multicall', $result['calls'], true),
                    $what . ': by asking rTorrent for it: ' . json_encode($result['calls']),
                );
            }
        }
    }

    private function fromPanel($policy, $method = 'POST')
    {
        $headers = [$this->basic(), 'Origin: https://panel.example:8443'];
        return $this->request(['echo'], true, false, $headers, 'application/json', '{"mode":"list"}', $method, false, $policy);
    }

    private function assertGatewayRefusal($result, $status, $error)
    {
        $this->assertStatus($result, $status);
        $this->assertEquals('application/json; charset=UTF-8', $result['headers']['content-type'] ?? null);
        $this->assertEquals(['error' => $error], json_decode($result['body'], true), 'the gateway explains its refusal in JSON');
        $this->assertEquals(0, $result['runs'], 'the gateway does not run');
        $this->assertEquals([], $result['calls'], 'rTorrent receives no request');
    }

    private function echoed($result)
    {
        $json = substr($result['body'], 0, (int) strpos($result['body'], "\n"));
        $answer = json_decode($json, true);
        if (!is_array($answer)) {
            throw new Exception('the echo gateway did not answer: ' . $result['status'] . ' ' . substr($result['body'], 0, 300));
        }
        return $answer;
    }
}
