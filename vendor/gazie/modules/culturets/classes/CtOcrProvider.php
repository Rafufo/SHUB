<?php
/*
 * CulturaETS — OCR provider boundary (local service; boundary mandatory per ARCHITECTURE §12).
 * Talks to the private local OCR microservice (services/ocr, PaddleOCR local inference).
 * No hosted OCR API and no credentials/token. Service URL from env OCR_SERVICE_URL.
 */

interface CtOcrProviderInterface
{
    /**
     * Service health.
     *
     * @return array{ok:bool,status:?string,engine:?string}
     */
    public function health();

    /**
     * OCR one image, returning a structured page result.
     *
     * @param  string $imageBytes Raw image bytes
     * @return array{ok:bool,error:?string,engine:?string,pages:array}
     */
    public function ocrImage($imageBytes);
}

class CtLocalOcrProvider implements CtOcrProviderInterface
{
    /** @var string */
    private $baseUrl;
    /** @var callable|null transport(string $method,string $url,?string $body,?string $contentType): array */
    private $transport;

    /**
     * @param string|null   $baseUrl   Defaults to env OCR_SERVICE_URL, else a private host.
     * @param callable|null  $transport Injected HTTP transport (defaults to cURL).
     */
    public function __construct($baseUrl = null, $transport = null)
    {
        if ($baseUrl === null) {
            $env = getenv('OCR_SERVICE_URL');
            $baseUrl = ($env !== false && $env !== '') ? $env : 'http://localhost:8081';
        }
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->transport = $transport;
    }

    /**
     * {@inheritdoc}
     */
    public function health()
    {
        $resp = $this->send('GET', $this->baseUrl . '/health', null, null);
        $ok = is_array($resp) && isset($resp['status']) && $resp['status'] === 'ok';
        return array(
            'ok' => $ok,
            'status' => is_array($resp) && isset($resp['status']) ? $resp['status'] : null,
            'engine' => is_array($resp) && isset($resp['engine']) ? $resp['engine'] : null,
        );
    }

    /**
     * {@inheritdoc}
     */
    public function ocrImage($imageBytes)
    {
        if ($imageBytes === '' || $imageBytes === null) {
            return array('ok' => false, 'error' => 'no_image', 'engine' => null, 'pages' => array());
        }
        $body = json_encode(array('image_base64' => base64_encode($imageBytes)));
        $resp = $this->send('POST', $this->baseUrl . '/ocr', $body, 'application/json');
        if (!is_array($resp) || isset($resp['error']) || !isset($resp['pages'])) {
            $err = is_array($resp) && isset($resp['error']) ? $resp['error'] : 'ocr_failed';
            return array('ok' => false, 'error' => $err, 'engine' => null, 'pages' => array());
        }
        return array(
            'ok' => true,
            'error' => null,
            'engine' => isset($resp['engine']) ? $resp['engine'] : null,
            'pages' => $resp['pages'],
        );
    }

    /**
     * @param  string      $method
     * @param  string      $url
     * @param  string|null $body
     * @param  string|null $contentType
     * @return array
     */
    private function send($method, $url, $body, $contentType)
    {
        if (is_callable($this->transport)) {
            return call_user_func($this->transport, $method, $url, $body, $contentType);
        }
        return $this->curl($method, $url, $body, $contentType);
    }

    /**
     * Default cURL transport (no auth header: the service is a private local endpoint).
     *
     * @param  string      $method
     * @param  string      $url
     * @param  string|null $body
     * @param  string|null $contentType
     * @return array
     */
    private function curl($method, $url, $body, $contentType)
    {
        $ch = curl_init($url);
        $headers = array();
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 120);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) $body);
            if ($contentType) {
                $headers[] = 'Content-Type: ' . $contentType;
            }
        }
        if ($headers) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        $out = curl_exec($ch);
        if ($out === false) {
            $e = curl_error($ch);
            curl_close($ch);
            return array('error' => 'transport:' . $e);
        }
        curl_close($ch);
        $decoded = json_decode($out, true);
        return is_array($decoded) ? $decoded : array('error' => 'bad_response');
    }
}
