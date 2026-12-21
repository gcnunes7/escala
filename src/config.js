'use strict';

const path = require('path');

function bool(value, fallback) {
  if (value === undefined || value === '') return fallback;
  return ['1', 'true', 'sim', 'yes'].includes(String(value).toLowerCase());
}

function int(value, fallback) {
  const n = parseInt(value, 10);
  return Number.isFinite(n) && n > 0 ? n : fallback;
}

function loadConfig(env = process.env) {
  const root = path.join(__dirname, '..');
  return {
    port: int(env.PORT, 3000),
    sessionSecret: env.SESSION_SECRET || '',
    sessionHours: int(env.SESSION_HOURS, 8),
    calendarId: env.GOOGLE_CALENDAR_ID || '',
    keyFile: env.GOOGLE_SERVICE_ACCOUNT_KEY_FILE
      ? path.resolve(root, env.GOOGLE_SERVICE_ACCOUNT_KEY_FILE)
      : '',
    timezone: env.TIMEZONE || 'America/Sao_Paulo',
    dataDir: env.DATA_DIR ? path.resolve(root, env.DATA_DIR) : path.join(root, 'data'),
    login: {
      maxFailures: int(env.LOGIN_MAX_FAILURES, 5),
      windowMinutes: int(env.LOGIN_WINDOW_MINUTES, 15),
      blockMinutes: int(env.LOGIN_BLOCK_MINUTES, 15),
    },
    maxQueryDays: int(env.MAX_QUERY_DAYS, 366),
    deleteAdminOnly: bool(env.DELETE_ADMIN_ONLY, false),
    cookieSecure: bool(env.COOKIE_SECURE, env.NODE_ENV === 'production'),
  };
}

module.exports = { loadConfig };
