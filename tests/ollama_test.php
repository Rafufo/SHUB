<?php
/*
 * CulturaETS — Ollama client contract test (framework-free, fake transport stub).
 */
$M = __DIR__ . '/../vendor/gazie/modules/culturets/classes';
require($M . '/CtOllamaClient.php');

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
$stub = function ($method, $url, $body, $ct, $timeout) use (&$captured) {
    $captured = compact('method', 'url', 'body', 'ct', 'timeout');
    if (strpos($url, '/api/version') !== false) {
        return array('version' => '0.3.0');
    }
    if (strpos($url, '/api/generate') !== false) {
        $req = json_decode($body, true);
        if (isset($req['format'])) {
            return array('response' => '{"denominazione":"Ente X","cf":"01234567897"}');
        }
        return array('response' => 'Testo generato localmente.');
    }
    if (strpos($url, '/api/embeddings') !== false) {
        return array('embedding' => array(0.1, 0.2, 0.3));
    }
    return array('error' => 'unknown');
};

$c = new CtOllamaClient(array(
    'url' => 'http://ollama:11434',
    'models' => array('extraction' => 'llama3.1', 'general' => 'llama3.1', 'embedding' => 'nomic-embed-text'),
    'timeout' => 42,
    'temperature' => 0.0,
), $stub);

// --- Local URL + model names configurable ---
check($c->url() === 'http://ollama:11434', 'local URL configurable');
check($c->model('extraction') === 'llama3.1' && $c->model('embedding') === 'nomic-embed-text', 'model names configurable');

// --- Health ---
$h = $c->health();
check($h['ok'] && $h['version'] === '0.3.0', 'health status via /api/version');

// --- Generate (non-streaming) ---
$g = $c->generate('Ciao');
check($g['ok'] && $g['response'] === 'Testo generato localmente.', 'generate returns response');
$req = json_decode($captured['body'], true);
check($req['stream'] === false && $req['model'] === 'llama3.1', 'generate posts model + stream=false');
check((int) $captured['timeout'] === 42, 'configured timeout passed to transport');

// --- Structured output (JSON schema) ---
$schema = array('type' => 'object', 'properties' => array('cf' => array('type' => 'string')));
$s = $c->structured('Estrai', $schema);
check($s['ok'] && $s['data']['cf'] === '01234567897', 'structured output parsed');
$req2 = json_decode($captured['body'], true);
check(isset($req2['format']) && $req2['model'] === 'llama3.1', 'structured request carries format schema + extraction model');

// --- Embeddings ---
$e = $c->embeddings('testo');
check($e['ok'] && $e['embedding'] === array(0.1, 0.2, 0.3), 'embeddings returned');

// --- No cloud fallback: transport error just fails ---
$errT = function ($m, $u, $b, $c2, $t) {
    return array('error' => 'transport:refused');
};
$ce = new CtOllamaClient(array('url' => 'http://localhost:11434'), $errT);
check($ce->generate('x')['ok'] === false, 'local failure returns error (no cloud fallback)');

// --- Source has no cloud provider / credentials ---
$src = file_get_contents($M . '/CtOllamaClient.php');
check(!preg_match('/openai|anthropic|api\.openai|api\.anthropic|Authorization\s*:|Bearer\s|api[_-]?key\s*[=:]/i', $src), 'no cloud provider / credentials in client');
check(strpos($src, 'localhost:11434') !== false, 'default endpoint is local');

echo ($failures === 0 ? "OLLAMA TEST PASS\n" : "OLLAMA TEST FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
