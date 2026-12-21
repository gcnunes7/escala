#!/usr/bin/env node
'use strict';

// Modo demonstração: sobe o Win.Calend com uma agenda falsa em memória e um usuário
// "demo" (senha "demo1234"), sem precisar do Google. Nada é gravado no Google; os
// arquivos ficam numa pasta temporária. Útil para ver a interface no iPhone.

const fs = require('fs');
const os = require('os');
const path = require('path');
const bcrypt = require('bcryptjs');
const crypto = require('crypto');
const { createApp } = require('../src/server');
const { loadConfig } = require('../src/config');
const { createFakeCalendar } = require('../src/fakeCalendar');

const dataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'win-calend-demo-'));
fs.writeFileSync(path.join(dataDir, 'users.json'), JSON.stringify({
  users: [{
    id: 'usr_demo',
    username: 'demo',
    displayName: 'Demo',
    passwordHash: bcrypt.hashSync('demo1234', 10),
    role: 'admin',
    active: true,
    createdAt: new Date().toISOString(),
  }],
}));

const config = {
  ...loadConfig(),
  dataDir,
  sessionSecret: crypto.randomBytes(32).toString('hex'),
  cookieSecure: false,
};
const { app } = createApp({ config, calendar: createFakeCalendar() });
app.listen(config.port, () => {
  console.log(`Win.Calend (demonstração) em http://localhost:${config.port}`);
  console.log('Usuário: demo  Senha: demo1234  (agenda falsa, em memória)');
});
