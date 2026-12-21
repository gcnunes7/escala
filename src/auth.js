'use strict';

// Login com usuários em data/users.json, senhas com bcrypt, sessões em memória
// identificadas por cookie httpOnly assinado, e limite de tentativas.

const crypto = require('crypto');
const bcrypt = require('bcryptjs');

const USERS_FILE = 'users.json';
const COOKIE = 'wc_sid';
// Hash válido de uma senha aleatória: usado quando o usuário não existe, para o tempo de resposta não revelar isso.
const DUMMY_HASH = bcrypt.hashSync(crypto.randomBytes(16).toString('hex'), 10);

function createAuth({ store, audit, config, now = () => new Date() }) {
  const sessions = new Map();
  const failures = new Map(); // chave -> { times: [ms], blockedUntil: ms }
  const ttlMs = config.sessionHours * 3600 * 1000;

  function loadUsers() {
    const data = store.readJson(USERS_FILE, { users: [] });
    return Array.isArray(data.users) ? data.users : [];
  }

  function publicUser(u) {
    return { id: u.id, username: u.username, displayName: u.displayName, role: u.role };
  }

  function limiterKeys(username, ip) {
    return [`u:${String(username || '').toLowerCase()}`, `ip:${ip || '?'}`];
  }

  function isBlocked(username, ip) {
    const t = now().getTime();
    return limiterKeys(username, ip).some((k) => {
      const f = failures.get(k);
      return f && f.blockedUntil > t;
    });
  }

  function registerFailure(username, ip) {
    const t = now().getTime();
    const windowMs = config.login.windowMinutes * 60000;
    for (const k of limiterKeys(username, ip)) {
      const f = failures.get(k) || { times: [], blockedUntil: 0 };
      f.times = f.times.filter((x) => t - x < windowMs);
      f.times.push(t);
      if (f.times.length >= config.login.maxFailures) {
        f.blockedUntil = t + config.login.blockMinutes * 60000;
        f.times = [];
      }
      failures.set(k, f);
    }
  }

  function clearFailures(username) {
    failures.delete(limiterKeys(username, '')[0]);
  }

  /** Retorna { ok, user } | { ok:false, status, error }. */
  async function login(username, password, ip) {
    const uname = String(username || '').trim().toLowerCase().slice(0, 80);
    const pwd = String(password || '').slice(0, 200);
    if (isBlocked(uname, ip)) {
      audit.log({ username: uname || null, action: 'LOGIN_FAIL', extra: { ip, blocked: true } });
      return { ok: false, status: 429, error: 'Muitas tentativas. Tente novamente em alguns minutos.' };
    }
    const user = loadUsers().find((u) => u.username.toLowerCase() === uname);
    const match = await bcrypt.compare(pwd, user ? user.passwordHash : DUMMY_HASH);
    if (!user || !match || user.active === false) {
      registerFailure(uname, ip);
      audit.log({ userId: user ? user.id : null, username: uname || null, action: 'LOGIN_FAIL', extra: { ip } });
      return { ok: false, status: 401, error: 'Usuário ou senha inválidos' };
    }
    clearFailures(uname);
    audit.log({ userId: user.id, username: user.username, action: 'LOGIN_OK', extra: { ip } });
    return { ok: true, user: publicUser(user) };
  }

  function createSession(user) {
    const sid = crypto.randomBytes(32).toString('hex');
    sessions.set(sid, { sid, user, expiresAt: now().getTime() + ttlMs, chat: null });
    return sid;
  }

  function getSession(sid) {
    if (!sid) return null;
    const s = sessions.get(sid);
    if (!s) return null;
    if (s.expiresAt <= now().getTime()) {
      sessions.delete(sid);
      return null;
    }
    // Usuário desativado depois do login perde o acesso.
    const current = loadUsers().find((u) => u.id === s.user.id);
    if (!current || current.active === false) {
      sessions.delete(sid);
      return null;
    }
    return s;
  }

  function destroySession(sid) {
    sessions.delete(sid);
  }

  function cookieOptions() {
    return {
      httpOnly: true,
      signed: true,
      sameSite: 'lax',
      secure: config.cookieSecure,
      maxAge: ttlMs,
      path: '/',
    };
  }

  /** Middleware: exige sessão válida. */
  function requireSession(req, res, next) {
    const s = getSession(req.signedCookies && req.signedCookies[COOKIE]);
    if (!s) {
      res.status(401).json({ error: 'Sua sessão expirou. Entre novamente.' });
      return;
    }
    req.session = s;
    next();
  }

  return {
    COOKIE, login, createSession, getSession, destroySession, cookieOptions, requireSession,
  };
}

module.exports = { createAuth, USERS_FILE };
