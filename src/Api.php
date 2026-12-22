<?php
declare(strict_types=1);

namespace WinCalend;

use Closure;
use DateTimeImmutable;

/**
 * API interna (frontend ↔ backend), independente de $_SESSION para poder ser testada.
 * handle() devolve [status HTTP, corpo JSON, ação de sessão: null|'login'|'logout'].
 */
final class Api
{
    public readonly Store $store;
    public readonly Audit $audit;
    public readonly Auth $auth;
    public readonly Catalog $catalog;
    public readonly Roles $roles;
    public readonly Escala $escala;
    public readonly Users $users;
    public readonly Chatbot $chatbot;
    public readonly Search $search;
    public readonly Reminders $reminders;

    /** @param (Closure():DateTimeImmutable)|null $now */
    public function __construct(public readonly Config $config, CalendarClient $calendar, ?Closure $now = null)
    {
        $now ??= static fn (): DateTimeImmutable => new DateTimeImmutable('now');
        $tz = $config->timezone;
        $this->store = new Store($config->dataDir);
        $this->audit = new Audit($this->store, $tz, $now);
        $this->auth = new Auth($this->store, $this->audit, $config, $now);
        $this->catalog = new Catalog($this->store, $tz, $now);
        $this->roles = new Roles($this->store, $tz, $now);
        $this->users = new Users($this->store, $tz, $now);
        $this->escala = new Escala($calendar, $this->audit, $this->store, $tz, $now);
        $this->reminders = new Reminders($this->store, $this->escala, $tz, $config->maxQueryDays, $now);
        $this->search = new Search($this->escala, $this->catalog, $this->roles, $tz, $config->maxQueryDays, $now);
        $this->chatbot = new Chatbot($this->catalog, $this->roles, $this->escala, $this->audit, $this->users, $tz, $config->maxQueryDays, $config->deleteAdminOnly, $now);
    }

    /** @return array{0:int,1:array,2:?string} */
    public function handle(string $method, string $route, array $body, array &$session, string $ip): array
    {
        $route = trim($route, '/');

        if ($method === 'POST' && $route === 'login') {
            $r = $this->auth->login($body['username'] ?? null, $body['password'] ?? null, $ip);
            if (!$r['ok']) {
                return [$r['status'], ['error' => $r['error']], null];
            }
            $session = ['user' => $r['user'], 'expiresAt' => $this->auth->expiresAt()];
            return [200, ['displayName' => $r['user']['displayName'], 'role' => $r['user']['role']], 'login'];
        }

        if ($method === 'POST' && $route === 'logout') {
            $session = [];
            return [200, ['ok' => true], 'logout'];
        }

        $known = ['GET me', 'POST chat', 'POST chat/start', 'GET search/options', 'POST search', 'GET reminders', 'POST reminders/set'];
        if (!in_array("$method $route", $known, true)) {
            return [404, ['error' => 'Rota não encontrada.'], null];
        }

        $user = $this->auth->sessionUser($session);
        if (!$user) {
            $session = [];
            return [401, ['error' => 'Sua sessão expirou. Entre novamente.'], 'logout'];
        }
        $session['user'] = $user;

        if ($route === 'me') {
            $full = $this->users->get($user['id']) ?? $user;
            return [200, ['username' => $user['username'], 'displayName' => $user['displayName'], 'role' => $user['role'], 'level' => Users::level($full)], null];
        }

        if ($route === 'search/options') {
            return [200, $this->search->options(), null];
        }

        if ($route === 'reminders') {
            try {
                return [200, $this->reminders->list($user['id']), null];
            } catch (CalendarException $e) {
                error_log('[win-calend] ' . $e->getMessage());
                return [502, ['error' => 'Não consegui falar com o Google Calendar agora. Tente de novo.'], null];
            }
        }

        if ($route === 'reminders/set') {
            $ids = $body['ids'] ?? null;
            if (!is_array($ids) || count($ids) > Reminders::MAX_PER_USER || !isset($body['on']) || !is_bool($body['on'])) {
                return [400, ['error' => 'Requisição inválida.'], null];
            }
            $total = $this->reminders->set($user['id'], array_values(array_filter($ids, 'is_string')), $body['on']);
            return [200, ['ok' => true, 'total' => $total], null];
        }

        if ($route === 'search') {
            try {
                $out = $this->search->run($body);
                $mine = $this->reminders->ids($user['id']);
                foreach ($out['results'] as &$r) {
                    $r['reminded'] = in_array($r['id'], $mine, true);
                }
                unset($r);
                return [200, $out, null];
            } catch (\InvalidArgumentException $e) {
                return [400, ['error' => $e->getMessage()], null];
            } catch (CalendarException $e) {
                error_log('[win-calend] ' . $e->getMessage());
                return [502, ['error' => 'Não consegui falar com o Google Calendar agora. Tente de novo.'], null];
            }
        }

        if ($route === 'chat/start') {
            return [200, $this->chatbot->start($session), null];
        }

        // POST chat
        $input = [];
        if (isset($body['optionId']) && is_string($body['optionId']) && strlen($body['optionId']) <= 100) {
            $input['optionId'] = $body['optionId'];
        } elseif (isset($body['text']) && is_string($body['text'])) {
            $input['text'] = $body['text'];
        } else {
            return [400, ['error' => 'Envie um texto ou escolha uma opção.'], null];
        }
        if (empty($session['chat'])) {
            $this->chatbot->start($session);
        }
        $out = $this->chatbot->handle($session, $input);
        if (!empty($out['logout'])) {
            $session = [];
            return [200, $out, 'logout'];
        }
        return [200, $out, null];
    }
}
