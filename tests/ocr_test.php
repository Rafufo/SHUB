<?php
/*
 * CulturaETS — OCR provider unit test (framework-free). Uses a fake transport (fixture):
 * no PaddleOCR / no network required.
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOcrProvider.php');

$failures = 0;
function check($cond, $msg)
{
    global $failures;
    echo ($cond ? "  ok: " : "  FAIL: ") . $msg . "\n";
    if (!$cond) {
        $failures++;
    }
}

$captured = array();
$transport = function ($method, $url, $body, $ct) use (&$captured) {
    $captured = array('method' => $method, 'url' => $url, 'body' => $body, 'ct' => $ct);
    if (strpos($url, '/health') !== false) {
        return array('status' => 'ok', 'engine' => 'paddleocr', 'model_loaded' => false);
    }
    // structured page result fixture
    return array('engine' => 'paddleocr', 'pages' => array(
        array('page' => 1, 'text' => "STATUTO\nEnte Cultura Viva", 'lines' => array(
            array('text' => 'STATUTO', 'confidence' => 0.99, 'bbox' => array(array(10, 10), array(90, 10), array(90, 30), array(10, 30))),
            array('text' => 'Ente Cultura Viva', 'confidence' => 0.97, 'bbox' => array(array(10, 40), array(200, 40), array(200, 60), array(10, 60))),
        )),
    ));
};

$p = new CtLocalOcrProvider('http://ocr:8081', $transport);

// --- Health endpoint ---
$h = $p->health();
check($h['ok'] && $h['engine'] === 'paddleocr', 'health endpoint reports ok/paddleocr');

// --- Image input contract + structured page result ---
$res = $p->ocrImage("\x89PNG fake image bytes");
check($res['ok'] && $res['engine'] === 'paddleocr', 'ocr returns engine');
check(count($res['pages']) === 1 && $res['pages'][0]['page'] === 1, 'one structured page');
check(strpos($res['pages'][0]['text'], 'Ente Cultura Viva') !== false, 'page text present');
$line = $res['pages'][0]['lines'][0];
check(isset($line['text'], $line['confidence'], $line['bbox']), 'lines carry text/confidence/bbox');
// request contract: base64 image sent as JSON to /ocr
check($captured['method'] === 'POST' && strpos($captured['url'], '/ocr') !== false && $captured['ct'] === 'application/json', 'ocr posts JSON to /ocr');
$sent = json_decode($captured['body'], true);
check(isset($sent['image_base64']) && base64_decode($sent['image_base64']) === "\x89PNG fake image bytes", 'image sent base64-encoded');

// --- Empty input rejected ---
check($p->ocrImage('')['error'] === 'no_image', 'empty image rejected');

// --- Error propagation ---
$errT = function ($m, $u, $b, $c) {
    return array('error' => 'ocr_failed');
};
$pe = new CtLocalOcrProvider('http://ocr:8081', $errT);
check($pe->ocrImage('x')['ok'] === false, 'service error propagated');

// --- No hosted API / credentials ---
$src = file_get_contents($M . '/CtOcrProvider.php');
check(!preg_match('/Authorization\s*:|Bearer\s|api[_-]?key\s*[=:]/i', $src), 'no auth/token/api-key used in OCR client');
check(!preg_match('/https?:\/\/[a-z0-9.-]*\.(com|io|ai)\//i', $src), 'no hosted OCR endpoint in client');
// default endpoint is a private/local host
check(strpos($src, 'localhost:8081') !== false, 'default endpoint is local/private');

echo ($failures === 0 ? "OCR TEST PASS\n" : "OCR TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
