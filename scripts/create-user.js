#!/usr/bin/env node
'use strict';

// Cria um usuário em data/users.json. Uso:
//   npm run create-user -- --username maria --name "Maria Silva" --role lider
// A senha é pedida no terminal, sem eco. Só o hash bcrypt é gravado.

const path = require('path');
const crypto = require('crypto');
const readline = require('readline');
const bcrypt = require('bcryptjs');

require('dotenv').config({ path: path.join(__dirname, '..', '.env'), quiet: true });
const { loadConfig } = require('../src/config');
const { createStore } = require('../src/store');
const { USERS_FILE } = require('../src/auth');
const { isoWithOffset } = require('../src/dates');

function parseArgs(argv) {
  const out = {};
  for (let i = 0; i < argv.length; i += 1) {
    const a = argv[i];
    if (a.startsWith('--')) {
      out[a.slice(2)] = argv[i + 1];
      i += 1;
    }
  }
  return out;
}

function askHidden(question) {
  return new Promise((resolve) => {
    const rl = readline.createInterface({ input: process.stdin, output: process.stdout, terminal: true });
    let muted = false;
    // eslint-disable-next-line no-underscore-dangle
    const write = rl._writeToOutput;
    // eslint-disable-next-line no-underscore-dangle
    rl._writeToOutput = function writeMuted(s) {
      if (muted && s !== '\r\n' && s !== '\n') return;
      write.call(rl, s);
    };
    rl.question(question, (answer) => {
      rl.close();
      process.stdout.write('\n');
      resolve(answer);
    });
    muted = true;
  });
}

async function main() {
  const args = parseArgs(process.argv.slice(2));
  const username = String(args.username || '').trim().toLowerCase();
  const displayName = String(args.name || '').trim();
  const role = String(args.role || 'lider').trim();

  if (!/^[a-z0-9._-]{2,40}$/.test(username)) {
    console.error('Informe --username com 2 a 40 caracteres (letras minúsculas, números, ponto, hífen ou sublinhado).');
    process.exit(1);
  }
  if (!displayName || displayName.length > 80) {
    console.error('Informe --name com 1 a 80 caracteres.');
    process.exit(1);
  }
  if (!['admin', 'lider'].includes(role)) {
    console.error('--role deve ser "admin" ou "lider".');
    process.exit(1);
  }

  const config = loadConfig();
  const store = createStore(config.dataDir);
  const data = store.readJson(USERS_FILE, { users: [] });
  data.users = data.users || [];
  if (data.users.some((u) => u.username.toLowerCase() === username)) {
    console.error(`Já existe um usuário "${username}".`);
    process.exit(1);
  }

  const password = await askHidden('Senha (mínimo 8 caracteres): ');
  if (password.length < 8) {
    console.error('A senha precisa ter pelo menos 8 caracteres.');
    process.exit(1);
  }
  const again = await askHidden('Repita a senha: ');
  if (again !== password) {
    console.error('As senhas não conferem.');
    process.exit(1);
  }

  data.users.push({
    id: `usr_${crypto.randomBytes(6).toString('hex')}`,
    username,
    displayName,
    passwordHash: bcrypt.hashSync(password, 10),
    role,
    active: true,
    createdAt: isoWithOffset(new Date(), config.timezone),
  });
  store.writeJson(USERS_FILE, data);
  console.log(`Usuário "${username}" (${role}) criado.`);
}

main();
