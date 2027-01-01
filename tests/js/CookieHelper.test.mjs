import assert from 'node:assert/strict'
import test from 'node:test'

import { getCookie, setCookie } from '../../assets/Security/CookieHelper.js'

function withCookies(header, fn) {
  globalThis.document = { cookie: header }
  try {
    fn()
  } finally {
    delete globalThis.document
  }
}

test('returns the value of the requested cookie', () => {
  withCookies('a=1; BEARER=abc.def; b=2', () => {
    assert.equal(getCookie('BEARER'), 'abc.def')
  })
})

test('returns null for a missing cookie', () => {
  withCookies('a=1', () => {
    assert.equal(getCookie('BEARER'), null)
  })
})

test('does not match a cookie whose name only ends with the requested name', () => {
  withCookies('xBEARER=evil; BEARER=good', () => {
    assert.equal(getCookie('BEARER'), 'good')
  })
})

test('decodes percent-encoded values', () => {
  withCookies('name=Cat%20Rob', () => {
    assert.equal(getCookie('name'), 'Cat Rob')
  })
})

test('an encoded semicolon stays part of the value', () => {
  withCookies('a=x%3By; BEARER=tok', () => {
    assert.equal(getCookie('a'), 'x;y')
    assert.equal(getCookie('BEARER'), 'tok')
  })
})

test('a malformed cookie elsewhere does not break the lookup', () => {
  withCookies('foo=100%; BEARER=abc.def', () => {
    assert.equal(getCookie('BEARER'), 'abc.def')
    assert.equal(getCookie('foo'), '100%')
  })
})

test('setCookie writes a cookie readable by getCookie', () => {
  withCookies('', () => {
    setCookie('hl', 'de')
    assert.equal(document.cookie, 'hl=de;path=/')
    assert.equal(getCookie('hl'), 'de')
  })
})

test('setCookie preserves punctuation without creating another cookie', () => {
  withCookies('', () => {
    setCookie('note', 'a;b=c %')
    assert.equal(document.cookie, 'note=a%3Bb%3Dc%20%25;path=/')
    assert.equal(getCookie('note'), 'a;b=c %')
    assert.equal(getCookie('b'), null)
  })
})
