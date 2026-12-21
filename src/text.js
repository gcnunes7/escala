'use strict';

/** Sem acentos, minúsculas, espaços aparados e simplificados. */
function normalize(text) {
  return String(text || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .replace(/\s+/g, ' ')
    .trim();
}

function clean(text) {
  return String(text || '').replace(/\s+/g, ' ').trim();
}

/** ["A","B","C"] -> "A, B e C" */
function joinNames(list) {
  if (list.length <= 1) return list.join('');
  return `${list.slice(0, -1).join(', ')} e ${list[list.length - 1]}`;
}

function slugify(text) {
  return normalize(text).replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '') || 'evento';
}

module.exports = { normalize, clean, joinNames, slugify };
