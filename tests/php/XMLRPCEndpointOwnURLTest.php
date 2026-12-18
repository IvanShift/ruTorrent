<?php

require_once(__DIR__ . '/RPC2EndpointFixture.php');

/** The XML protocol at the server's location and rpc2.php's optional own URL. */
class XMLRPCEndpointOwnURLTest extends RPC2EndpointFixture
{
    public function testTheOperatorLocationNeedsAnXMLMediaTypeButNoExtraCredentials()
    {
        $this->assertServedXML($this->request([], false, true, ['Cookie: session=1']), 'the operator location');
        $plain = $this->request([], false, true, ['Cookie: session=1'], 'text/plain');
        $this->assertStatus($plain, '415 Unsupported Media Type');
        $this->assertFault($plain, 'XML Content-Type required.');
        $this->assertEquals([], $plain['calls'], 'a plain form never reaches rTorrent');
    }

    public function testItsOwnURLRejectsForeignXMLWithCredentials()
    {
        foreach (['Origin: null', 'Origin: https://elsewhere.example', 'Sec-Fetch-Site: cross-site'] as $header) {
            $result = $this->request([], true, false, [$this->basic(), $header]);
            $this->assertStatus($result, '403 Forbidden');
            $this->assertEquals([], $result['calls'], $header . ': no daemon call');
        }
    }

    public function testItsOwnURLIsInertWithTheShippedConfiguration()
    {
        $result = $this->request([], false, false, [$this->basic()]);
        $this->assertStatus($result, '404 Not Found');
        $this->assertEquals([], $result['calls'], 'nothing reaches rTorrent');
    }

    public function testHttpCredentialsAreServedAtItsOwnURL()
    {
        $this->assertServedXML($this->request([], true, false, [$this->basic()]), 'Basic credentials');
        $this->assertServedXML(
            $this->request([], true, false, [$this->basic()], 'text/xml; charset=UTF-8'),
            'Basic credentials with a charset parameter',
        );
    }

    public function testACookieAloneIsRefused()
    {
        $result = $this->request([], true, false, ['Cookie: session=1']);
        $this->assertStatus($result, '403 Forbidden');
        $this->assertFault($result, 'A cookie alone does not authorise XMLRPC requests here');
        $this->assertEquals(null, $result['headers']['www-authenticate'] ?? null, 'and no credential prompt');
        $this->assertEquals([], $result['calls'], 'nothing reaches rTorrent');
        $this->assertTrue(strpos($result['log'], 'refused at its own URL: a cookie') !== false, 'the refusal is logged');
    }

    public function testACookieWithTheScriptHeaderIsServed()
    {
        $this->assertServedXML(
            $this->request([], true, false, ['Cookie: session=1', 'X-Requested-With: XMLHttpRequest'], 'application/xml'),
            'a cookie with X-Requested-With',
        );
    }

    public function testACrossSiteFormIsRefused()
    {
        // What a form on another site can make a logged-in browser send: a
        // text/plain body, the cookie, and any Basic credentials it holds.
        $form = ['Origin: https://elsewhere.example', 'Cookie: session=1'];
        $cookie = $this->request([], true, false, $form, 'text/plain');
        $this->assertStatus($cookie, '403 Forbidden');
        $this->assertEquals([], $cookie['calls'], 'a cookie alone cannot reach rTorrent');
        $ambient = $this->request([], true, false, array_merge($form, [$this->basic()]), 'text/plain');
        $this->assertStatus($ambient, '415 Unsupported Media Type');
        $this->assertEquals([], $ambient['calls'], 'a form with credentials cannot reach rTorrent');
        $this->assertFault($ambient, 'XMLRPC requests here must be sent as text/xml or application/xml.');
    }

    // Only an explicit HTML Accept header identifies navigation here.
    public function testNoCredentialAsksForOneOnlyOutsideABrowser()
    {
        $client = $this->request([], true, false, []);
        $this->assertStatus($client, '401 Unauthorized');
        $this->assertEquals(
            'Basic realm="ruTorrent XMLRPC", charset="UTF-8"',
            $client['headers']['www-authenticate'] ?? null,
            'a client without credentials is asked for Basic ones',
        );
        $this->assertEquals([], $client['calls'], 'nothing reaches rTorrent');

        $page = $this->request([], true, false, ['Accept: text/html,application/xhtml+xml']);
        $this->assertStatus($page, '401 Unauthorized');
        $this->assertEquals(null, $page['headers']['www-authenticate'] ?? null, 'a browser navigation gets no prompt');
    }

    private function assertFault($result, $message)
    {
        $this->assertTrue(strpos($result['body'], '<i4>-501</i4>') !== false, 'the answer is an XMLRPC fault');
        $this->assertTrue(strpos($result['body'], $message) !== false, 'the fault says: ' . $message);
    }
}
