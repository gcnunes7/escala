'use strict';

const path = require('path');
const express = require('express');
const cookieParser = require('cookie-parser');

const { loadConfig } = require('./config');
const { createStore } = require('./store');
const { createAudit } = require('./audit');
const { createAuth } = require('./auth');
const { createCatalog } = require('./catalog');
const { createEscalaService } = require('./escala');
const { createChatbot } = require('./chatbot');

/** Monta o app. `deps.calendar` permite injetar um cliente falso nos testes. */
function createApp({ config, calendar, now = () => new Date(), logger = console }) {
  if (!config.sessionSecret) throw new Error('SESSION_SECRET não configurado.');
  const store = createStore(config.dataDir);
  const audit = createAudit(store, { timezone: config.timezone, now });
  const auth = createAuth({ store, audit, config, now });
  const catalog = createCatalog(store, { timezone: config.timezone, now });
  const escala = createEscalaService({ calendar, audit, timezone: config.timezone, now });
  const chatbot = createChatbot({
    catalog,
    escala,
    audit,
    timezone: config.timezone,
    maxQueryDays: config.maxQueryDays,
    deleteAdminOnly: config.deleteAdminOnly,
    now,
  });

  const app = express();
  app.disable('x-powered-by');
  app.set('trust proxy', 'loopback');
  app.use(express.json({ limit: '16kb' }));
  app.use(cookieParser(config.sessionSecret));
  app.use((req, res, next) => {
    res.set('X-Content-Type-Options', 'nosniff');
    res.set('Referrer-Policy', 'same-origin');
    res.set('X-Frame-Options', 'DENY');
    next();
  });

  const api = express.Router();

  api.post('/login', async (req, res, next) => {
    try {
      const { username, password } = req.body || {};
      const result = await auth.login(username, password, req.ip);
      if (!result.ok) {
        res.status(result.status).json({ error: result.error });
        return;
      }
      const sid = auth.createSession(result.user);
      res.cookie(auth.COOKIE, sid, auth.cookieOptions());
      res.json({ displayName: result.user.displayName, role: result.user.role });
    } catch (err) {
      next(err);
    }
  });

  api.post('/logout', (req, res) => {
    const sid = req.signedCookies && req.signedCookies[auth.COOKIE];
    if (sid) auth.destroySession(sid);
    res.clearCookie(auth.COOKIE, { path: '/' });
    res.json({ ok: true });
  });

  api.get('/me', auth.requireSession, (req, res) => {
    const { username, displayName, role } = req.session.user;
    res.json({ username, displayName, role });
  });

  /** Reabre a conversa no menu (ao entrar ou recarregar a página). */
  api.post('/chat/start', auth.requireSession, (req, res) => {
    const out = chatbot.start(req.session);
    res.json({ ...out, inFlow: false });
  });

  api.post('/chat', auth.requireSession, async (req, res, next) => {
    try {
      const body = req.body || {};
      const input = {};
      if (typeof body.optionId === 'string' && body.optionId.length <= 100) input.optionId = body.optionId;
      else if (typeof body.text === 'string') input.text = body.text;
      else {
        res.status(400).json({ error: 'Envie um texto ou escolha uma opção.' });
        return;
      }
      if (!req.session.chat) chatbot.start(req.session);
      const out = await chatbot.handle(req.session, input);
      if (out.logout) {
        auth.destroySession(req.session.sid);
        res.clearCookie(auth.COOKIE, { path: '/' });
      }
      res.json(out);
    } catch (err) {
      next(err);
    }
  });

  app.use('/api', api);
  app.use('/api', (req, res) => res.status(404).json({ error: 'Rota não encontrada.' }));

  app.use(express.static(path.join(__dirname, '..', 'public'), {
    extensions: ['html'],
    setHeaders(res, filePath) {
      if (filePath.endsWith('.webmanifest')) res.set('Content-Type', 'application/manifest+json');
    },
  }));

  // eslint-disable-next-line no-unused-vars
  app.use((err, req, res, next) => {
    // Detalhes técnicos só no log; nunca senha, chave ou sessão.
    logger.error(`[erro] ${req.method} ${req.path}: ${err && err.message}`);
    if (err && err.type === 'entity.parse.failed') {
      res.status(400).json({ error: 'Requisição inválida.' });
      return;
    }
    res.status(500).json({ error: 'Algo deu errado. Tente novamente.' });
  });

  return { app, store, audit, catalog, escala, chatbot, auth };
}

function main() {
  require('dotenv').config({ path: path.join(__dirname, '..', '.env'), quiet: true });
  const config = loadConfig();
  if (!config.calendarId || !config.keyFile) {
    console.error('Configure GOOGLE_CALENDAR_ID e GOOGLE_SERVICE_ACCOUNT_KEY_FILE no .env (veja o README).');
    process.exit(1);
  }
  const { createGoogleCalendarClient } = require('./googleCalendar');
  const calendar = createGoogleCalendarClient({ calendarId: config.calendarId, keyFile: config.keyFile });
  const { app } = createApp({ config, calendar });
  app.listen(config.port, () => {
    console.log(`Win.Calend rodando na porta ${config.port}`);
  });
}

if (require.main === module) main();

module.exports = { createApp };
