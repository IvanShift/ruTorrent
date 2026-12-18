<?php

require_once(__DIR__ . '/TestCase.php');
require_once(__DIR__ . '/PhpProcess.php');

class GetPluginsAccessTest extends TestCase
{
    public function testCrossOriginClassicScriptCannotReadBootstrap()
    {
        list($out, $status) = $this->check([
            'HTTP_SEC_FETCH_SITE' => 'cross-site',
            'HTTP_SEC_FETCH_DEST' => 'script',
            'HTTP_REFERER' => 'http://127.0.0.1:19083/']);
        $this->assertSame('Forbidden', $out);
        $this->assertSame(0, $status);
    }

    public function testForeignOriginWinsEvenWithAjaxHeader()
    {
        list($out) = $this->check([
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'HTTP_ORIGIN' => 'http://127.0.0.1:19083',
            'HTTP_REFERER' => 'http://127.0.0.1:19082/']);
        $this->assertSame('Forbidden', $out);
    }

    public function testOpaqueOriginIsDenied()
    {
        list($out) = $this->check([
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_ORIGIN' => 'null']);
        $this->assertSame('Forbidden', $out);
    }

    public function testSameSiteDifferentPortIsDenied()
    {
        list($out) = $this->check([
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_SEC_FETCH_SITE' => 'same-site',
            'HTTP_REFERER' => 'http://127.0.0.1:19083/']);
        $this->assertSame('Forbidden', $out);
    }

    public function testSameOriginAjaxIsAllowed()
    {
        list($out, $status) = $this->check([
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'HTTP_REFERER' => 'http://127.0.0.1:19082/']);
        $this->assertSame('allowed', $out);
        $this->assertSame(0, $status);
    }

    public function testLegacySameOriginAjaxIsAllowed()
    {
        foreach (['XMLHttpRequest', 'xmlhttprequest'] as $value) {
            list($out) = $this->check(['HTTP_X_REQUESTED_WITH' => $value], 'strcasecmp');
            $this->assertSame('allowed', $out);
        }
        list($out) = $this->check(['HTTP_X_REQUESTED_WITH' => 'other']);
        $this->assertSame('Forbidden', $out);
    }

    public function testInternalHealthFlagIsAllowedWithoutBrowserHeaders()
    {
        list($out) = $this->check(['RUTORRENT_INTERNAL_PLUGIN_HEALTH' => '1']);
        $this->assertSame('allowed', $out);
    }

    public function testClientHeaderCannotImpersonateInternalHealth()
    {
        list($out) = $this->check(['HTTP_RUTORRENT_INTERNAL_PLUGIN_HEALTH' => '1']);
        $this->assertSame('Forbidden', $out);
    }

    public function testInternalHealthFlagCannotUsePost()
    {
        list($out) = $this->check(['REQUEST_METHOD' => 'POST',
            'RUTORRENT_INTERNAL_PLUGIN_HEALTH' => '1']);
        $this->assertSame('Forbidden', $out);
    }

    public function testHeaderlessExternalRequestIsDenied()
    {
        list($out) = $this->check([]);
        $this->assertSame('Forbidden', $out);
    }

    public function testGuardRunsBeforePluginLoading()
    {
        $source = file_get_contents(__DIR__ . '/../../php/getplugins.php');
        $this->assertTrue(strpos($source, 'Requests::requirePluginBootstrapRequest()') !== false);
        $this->assertTrue(strpos($source, 'Requests::requirePluginBootstrapRequest()')
            < strpos($source, "require_once('which.php')"));
    }
    private function check($headers, $disable = '')
    {
        $server = array_merge(['REQUEST_METHOD' => 'GET',
            'HTTP_HOST' => '127.0.0.1:19082', 'REQUEST_SCHEME' => 'http'], $headers);
        $code = '$_SERVER = json_decode(base64_decode($argv[1]), true);'
            . 'require_once ' . var_export(__DIR__ . '/../../php/utility/requests.php', true) . ';'
            . 'Requests::requirePluginBootstrapRequest(); echo "allowed";';
        $run = PhpProcess::run(array_merge(PhpProcess::sameIni(), [
            '-d', 'display_errors=0', '-d', 'error_log=', '-d', 'disable_functions=' . $disable,
            '-r', $code, base64_encode(json_encode($server)),
        ]));
        $expected = $run['out'] === 'Forbidden' ? "getplugins: refused request: same-origin AJAX required\n" : '';
        $this->assertSame($expected, $run['err'], 'the request produces only its expected refusal message');
        return [$run['out'], $run['code']];
    }
}
