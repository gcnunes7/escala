<?php
declare(strict_types=1);

namespace WinCalend;

/**
 * Cliente da Google Calendar API v3 usando conta de serviço, só com cURL e OpenSSL
 * (sem Composer), para rodar em hospedagem Linux com PHP 8.2.
 */
final class GoogleCalendar implements CalendarClient
{
    private const SCOPE = 'https://www.googleapis.com/auth/calendar.events';
    private const API = 'https://www.googleapis.com/calendar/v3';

    private ?array $key = null;

    public function __construct(
        private string $calendarId,
        private string $keyFile,
        private string $tokenCacheFile,
    ) {
    }

    private function loadKey(): array
    {
        if ($this->key === null) {
            $raw = is_file($this->keyFile) ? file_get_contents($this->keyFile) : false;
            $key = $raw ? json_decode($raw, true) : null;
            if (!is_array($key) || empty($key['client_email']) || empty($key['private_key'])) {
                throw new CalendarException('Chave da conta de serviço ausente ou inválida.');
            }
            $this->key = $key;
        }
        return $this->key;
    }

    private static function b64url(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private function accessToken(): string
    {
        if (is_file($this->tokenCacheFile)) {
            $c = json_decode((string) file_get_contents($this->tokenCacheFile), true);
            if (is_array($c) && ($c['exp'] ?? 0) > time() + 60 && !empty($c['token'])) {
                return $c['token'];
            }
        }
        $key = $this->loadKey();
        $tokenUri = $key['token_uri'] ?? 'https://oauth2.googleapis.com/token';
        $now = time();
        $header = self::b64url(Text::json(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = self::b64url(Text::json([
            'iss' => $key['client_email'],
            'scope' => self::SCOPE,
            'aud' => $tokenUri,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        $signature = '';
        if (!openssl_sign("$header.$claims", $signature, $key['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new CalendarException('Não foi possível assinar o token da conta de serviço.');
        }
        $jwt = "$header.$claims." . self::b64url($signature);
        [$status, $body] = $this->http('POST', $tokenUri, http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]), ['Content-Type: application/x-www-form-urlencoded']);
        $data = json_decode($body, true);
        if ($status !== 200 || empty($data['access_token'])) {
            throw new CalendarException("Falha ao obter token do Google (HTTP $status).");
        }
        $cache = ['token' => $data['access_token'], 'exp' => $now + (int) ($data['expires_in'] ?? 3600)];
        @file_put_contents($this->tokenCacheFile, Text::json($cache), LOCK_EX);
        @chmod($this->tokenCacheFile, 0600);
        return $data['access_token'];
    }

    /** @return array{0:int,1:string} */
    private function http(string $method, string $url, ?string $body, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $res = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) {
            throw new CalendarException("Erro de rede ao falar com o Google: $err");
        }
        return [$status, (string) $res];
    }

    private function api(string $method, string $path, array $query = [], ?array $json = null): array
    {
        $url = self::API . '/calendars/' . rawurlencode($this->calendarId) . $path;
        if ($query) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = ['Authorization: Bearer ' . $this->accessToken(), 'Accept: application/json'];
        $body = null;
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            $body = Text::json($json);
        }
        [$status, $resBody] = $this->http($method, $url, $body, $headers);
        if ($status === 401) {
            @unlink($this->tokenCacheFile);
        }
        if ($status < 200 || $status >= 300) {
            throw new CalendarException("Google Calendar respondeu HTTP $status em $method $path.");
        }
        return $resBody === '' ? [] : (array) json_decode($resBody, true);
    }

    public function listEvents(string $from, string $to): array
    {
        // Margem de um dia de cada lado e filtro exato por start.date logo abaixo.
        $query = [
            'timeMin' => Dates::addDays($from, -1) . 'T00:00:00Z',
            'timeMax' => Dates::addDays($to, 2) . 'T00:00:00Z',
            'singleEvents' => 'true',
            'maxResults' => '2500',
            'privateExtendedProperty' => 'source=' . self::SOURCE,
        ];
        $items = [];
        do {
            $res = $this->api('GET', '/events', $query);
            foreach ($res['items'] ?? [] as $e) {
                $items[] = $e;
            }
            $query['pageToken'] = $res['nextPageToken'] ?? null;
        } while ($query['pageToken']);

        return array_values(array_filter($items, static fn ($e) => ($e['status'] ?? '') !== 'cancelled'
            && isset($e['start']['date']) && $e['start']['date'] >= $from && $e['start']['date'] <= $to));
    }

    public function insertEvent(array $resource): array
    {
        return $this->api('POST', '/events', [], $resource);
    }

    public function updateEvent(string $id, array $resource): array
    {
        return $this->api('PUT', '/events/' . rawurlencode($id), [], $resource);
    }

    public function deleteEvent(string $id): void
    {
        $this->api('DELETE', '/events/' . rawurlencode($id));
    }
}
