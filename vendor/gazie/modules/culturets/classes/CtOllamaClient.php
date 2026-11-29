<?php
/*
 * CulturaETS — Ollama client (official local LLM runtime, ARCHITECTURE.md §9).
 * Talks ONLY to the configured local/private Ollama endpoint. There is NO cloud provider
 * fallback: if the local endpoint fails, an error is returned — never a call to a hosted LLM.
 * URL, model names, timeout, temperature and context are all configurable (env-driven).
 */

class CtOllamaClient
{
    /** @var string */
    private $url;
    /** @var array<string,string> */
    private $models;
    /** @var int */
    private $timeout;
    /** @var float */
    private $temperature;
    /** @var int */
    private $numCtx;
    /** @var callable|null transport(string $method,string $url,?string $body,?string $ct,int $timeout): array */
    private $transport;

    /**
     * @param array|null    $config   url, models[extraction|general|embedding], timeout, temperature, num_ctx
     * @param callable|null $transport Injected HTTP transport (defaults to cURL)
     */
    public function __construct($config = null, $transport = null)
    {
        $c = is_array($config) ? $config : array();
        $envUrl = getenv('OLLAMA_URL');
        $this->url = isset($c['url']) ? $c['url'] : (($envUrl !== false && $envUrl !== '') ? $envUrl : 'http://localhost:11434');
        $this->url = rtrim($this->url, '/');
        $models = isset($c['models']) && is_array($c['models']) ? $c['models'] : array();
        $this->models = array(
            'extraction' => isset($models['extraction']) ? $models['extraction'] : (getenv('OLLAMA_MODEL_EXTRACTION') ?: 'llama3.1'),
            'general' => isset($models['general']) ? $models['general'] : (getenv('OLLAMA_MODEL_GENERAL') ?: 'llama3.1'),
            'embedding' => isset($models['embedding']) ? $models['embedding'] : (getenv('OLLAMA_MODEL_EMBEDDING') ?: 'nomic-embed-text'),
        );
        $this->timeout = isset($c['timeout']) ? (int) $c['timeout'] : (int) (getenv('OLLAMA_TIMEOUT') ?: 60);
        $this->temperature = isset($c['temperature']) ? (float) $c['temperature'] : 0.0;
        $this->numCtx = isset($c['num_ctx']) ? (int) $c['num_ctx'] : 4096;
        $this->transport = $transport;
    }

    /**
     * @return string configured base URL
     */
    public function url()
    {
        return $this->url;
    }

    /**
     * @param  string $role extraction|general|embedding
     * @return string model name
     */
    public function model($role)
    {
        return isset($this->models[$role]) ? $this->models[$role] : $this->models['general'];
    }

    /**
     * Service health via /api/version (local only).
     *
     * @return array{ok:bool,version:?string}
     */
    public function health()
    {
        $resp = $this->send('GET', '/api/version', null, null);
        $ok = is_array($resp) && !empty($resp['version']);
        return array('ok' => $ok, 'version' => $ok ? $resp['version'] : null);
    }

    /**
     * Generate text (non-streaming). Optional JSON-schema structured output via $format.
     *
     * @param  string      $prompt
     * @param  string|null $model  Defaults to the general model
     * @param  array|null  $format JSON schema for structured output (Ollama 'format')
     * @param  array       $options Override temperature/num_ctx
     * @return array{ok:bool,error:?string,response:?string}
     */
    public function generate($prompt, $model = null, $format = null, array $options = array())
    {
        $payload = array(
            'model' => $model !== null ? $model : $this->models['general'],
            'prompt' => (string) $prompt,
            'stream' => false,
            'options' => array(
                'temperature' => isset($options['temperature']) ? (float) $options['temperature'] : $this->temperature,
                'num_ctx' => isset($options['num_ctx']) ? (int) $options['num_ctx'] : $this->numCtx,
            ),
        );
        if ($format !== null) {
            $payload['format'] = $format; // JSON schema -> structured output
        }
        $resp = $this->send('POST', '/api/generate', json_encode($payload), 'application/json');
        if (!is_array($resp) || isset($resp['error']) || !isset($resp['response'])) {
            $err = is_array($resp) && isset($resp['error']) ? $resp['error'] : 'llm_failed';
            return array('ok' => false, 'error' => $err, 'response' => null);
        }
        return array('ok' => true, 'error' => null, 'response' => $resp['response']);
    }

    /**
     * Structured generation: returns the decoded JSON object per the schema.
     *
     * @param  string      $prompt
     * @param  array       $schema
     * @param  string|null $model
     * @return array{ok:bool,error:?string,data:?array}
     */
    public function structured($prompt, array $schema, $model = null)
    {
        $r = $this->generate($prompt, $model !== null ? $model : $this->models['extraction'], $schema);
        if (!$r['ok']) {
            return array('ok' => false, 'error' => $r['error'], 'data' => null);
        }
        $data = json_decode($r['response'], true);
        if (!is_array($data)) {
            return array('ok' => false, 'error' => 'bad_json', 'data' => null);
        }
        return array('ok' => true, 'error' => null, 'data' => $data);
    }

    /**
     * Embeddings for a text.
     *
     * @param  string      $text
     * @param  string|null $model
     * @return array{ok:bool,error:?string,embedding:?array}
     */
    public function embeddings($text, $model = null)
    {
        $payload = array('model' => $model !== null ? $model : $this->models['embedding'], 'prompt' => (string) $text);
        $resp = $this->send('POST', '/api/embeddings', json_encode($payload), 'application/json');
        if (!is_array($resp) || !isset($resp['embedding'])) {
            return array('ok' => false, 'error' => 'embed_failed', 'embedding' => null);
        }
        return array('ok' => true, 'error' => null, 'embedding' => $resp['embedding']);
    }

    /**
     * @param  string      $method
     * @param  string      $path
     * @param  string|null $body
     * @param  string|null $ct
     * @return array
     */
    private function send($method, $path, $body, $ct)
    {
        $u = $this->url . $path;
        if (is_callable($this->transport)) {
            return call_user_func($this->transport, $method, $u, $body, $ct, $this->timeout);
        }
        return $this->curl($method, $u, $body, $ct);
    }

    /**
     * Default cURL transport (private local endpoint; no auth header, enforced timeout).
     *
     * @param  string      $method
     * @param  string      $url
     * @param  string|null $body
     * @param  string|null $ct
     * @return array
     */
    private function curl($method, $url, $body, $ct)
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(10, $this->timeout));
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) $body);
            if ($ct) {
                curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: ' . $ct));
            }
        }
        $out = curl_exec($ch);
        if ($out === false) {
            $e = curl_error($ch);
            curl_close($ch);
            return array('error' => 'transport:' . $e); // no cloud fallback — just fail
        }
        curl_close($ch);
        $decoded = json_decode($out, true);
        return is_array($decoded) ? $decoded : array('error' => 'bad_response');
    }
}
