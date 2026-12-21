'use strict';

const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

/** Leitura/escrita dos arquivos locais. Escrita atômica: arquivo temporário + rename. */
function createStore(dataDir) {
  fs.mkdirSync(dataDir, { recursive: true });

  function file(name) {
    return path.join(dataDir, name);
  }

  function readJson(name, fallback) {
    try {
      return JSON.parse(fs.readFileSync(file(name), 'utf8'));
    } catch (err) {
      if (err.code === 'ENOENT') return fallback;
      throw err;
    }
  }

  function writeJson(name, value) {
    const target = file(name);
    const tmp = `${target}.${process.pid}.${crypto.randomBytes(4).toString('hex')}.tmp`;
    const fd = fs.openSync(tmp, 'w', 0o600);
    try {
      fs.writeSync(fd, `${JSON.stringify(value, null, 2)}\n`);
      fs.fsyncSync(fd);
    } finally {
      fs.closeSync(fd);
    }
    fs.renameSync(tmp, target);
  }

  /** Somente acréscimo (JSONL). */
  function appendLine(name, value) {
    const fd = fs.openSync(file(name), 'a', 0o600);
    try {
      fs.writeSync(fd, `${JSON.stringify(value)}\n`);
      fs.fsyncSync(fd);
    } finally {
      fs.closeSync(fd);
    }
  }

  function readLines(name) {
    let text;
    try {
      text = fs.readFileSync(file(name), 'utf8');
    } catch (err) {
      if (err.code === 'ENOENT') return [];
      throw err;
    }
    return text.split('\n').filter(Boolean).map((l) => JSON.parse(l));
  }

  return { dataDir, readJson, writeJson, appendLine, readLines };
}

module.exports = { createStore };
