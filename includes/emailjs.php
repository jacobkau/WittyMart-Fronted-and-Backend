<?php

class EmailJsMailer
{
    private $publicKey;
    private $privateKey;
    private $serviceId;
    private $templateId;

    private function getEnv($key, $default = '') {
        $v = getenv($key);
        if ($v !== false && $v !== '') return $v;
        if (!empty($_ENV[$key]))    return $_ENV[$key];
        if (!empty($_SERVER[$key])) return $_SERVER[$key];
        return $default;
    }

    public function __construct()
    {
        $this->publicKey  = $this->getEnv('EMAILJS_PUBLIC_KEY');
        $this->privateKey = $this->getEnv('EMAILJS_PRIVATE_KEY');
        $this->serviceId  = $this->getEnv('EMAILJS_SERVICE_ID');
        $this->templateId = $this->getEnv('EMAILJS_TEMPLATE_ID');

        if (!$this->publicKey || !$this->serviceId || !$this->templateId) {
            error_log('EmailJS env missing: ' . json_encode([
                'publicKey'  => (bool)$this->publicKey,
                'privateKey' => (bool)$this->privateKey,
                'serviceId'  => (bool)$this->serviceId,
                'templateId' => (bool)$this->templateId,
            ]));
        }
    }

    public function send(array $templateParams): bool
    {
        if (!$this->publicKey || !$this->serviceId || !$this->templateId) {
            error_log('EmailJS server send: missing env vars');
            return false;
        }
        $templateParams['to_email']  = $templateParams['to_email']  ?? ($templateParams['email'] ?? '');
        $templateParams['message']   = $templateParams['message']   ?? ($templateParams['body'] ?? '');
        $templateParams['subject']   = $templateParams['subject']   ?? 'WittyMart Order Confirmation';
        $templateParams['from_name'] = $templateParams['from_name'] ?? ($templateParams['to_name'] ?? ($templateParams['name'] ?? 'WittyMart'));
        $templateParams['email'] = $templateParams['email'] ?? $templateParams['to_email'];
        $templateParams['name']  = $templateParams['name']  ?? $templateParams['from_name'];
        $templateParams['body']  = $templateParams['body']  ?? $templateParams['message'];

        if (empty($templateParams['to_email'])) {
            error_log('EmailJS send skipped: to_email is empty');
            return false;
        }

        $url = 'https://api.emailjs.com/api/v1.0/email/send';

        $payload = [
            'service_id'      => $this->serviceId,
            'template_id'     => $this->templateId,
            'user_id'         => $this->publicKey,
            'template_params' => $templateParams,
        ];

        if ($this->privateKey) {
            $payload['accessToken'] = $this->privateKey;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Origin: https://wittymart.onrender.com',
            ],
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 6,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($curlErr) {
            error_log('EmailJS server send cURL error: ' . $curlErr);
            return false;
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            error_log("EmailJS server send failed: HTTP {$httpCode} — {$response}");
            return false;
        }

        return true;
    }
}
