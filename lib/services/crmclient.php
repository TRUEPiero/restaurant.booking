<?php

namespace Restaurant\Booking;

use Bitrix\Main\Localization\Loc;

use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;

Loc::loadMessages(__FILE__);

class CrmClient
{
    private $webhook;

    public function __construct(string $webhook)
    {
        $this->webhook = CrmSettings::validateWebhook($webhook);
    }

    public function call(string $method, array $parameters = []): array
    {
        if (!preg_match('/^[a-z][a-z0-9.]+$/', $method)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_CLIENT_INVALID_METHOD'));
        }
        // Запрет редиректов не даёт передать токен другому узлу.
        $client = new HttpClient(['socketTimeout' => 5, 'streamTimeout' => 10]);
        $client->setRedirect(false);
        $client->setPrivateIp(false);
        $client->setTimeout(5);
        $client->setStreamTimeout(10);
        $response = $client->post($this->webhook . $method . '.json', $parameters);
        if ($response === false) {
            throw new \RuntimeException('CRM_HTTP_ERROR');
        }
        try {
            $data = Json::decode($response);
        } catch (\Throwable $error) {
            throw new \RuntimeException('CRM_RESPONSE_ERROR', 0, $error);
        }
        if (!is_array($data)) {
            throw new \RuntimeException('CRM_RESPONSE_ERROR');
        }
        if (isset($data['error'])) {
            $code = preg_replace('/[^A-Za-z0-9_]/', '', (string)$data['error']);
            throw new \RuntimeException('CRM_API_' . substr($code, 0, 60));
        }
        if ($client->getStatus() !== 200) {
            throw new \RuntimeException('CRM_HTTP_ERROR');
        }
        if (!array_key_exists('result', $data)) {
            throw new \RuntimeException('CRM_RESPONSE_ERROR');
        }
        return $data;
    }
}
