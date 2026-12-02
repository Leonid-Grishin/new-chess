import assert from 'node:assert/strict';
import test from 'node:test';
import {handleFormSubmit} from '../../resources/js/src/request-form-handler.js';

function page(t, response) {
  const previous = {document: globalThis.document, FormData: globalThis.FormData, fetch: globalThis.fetch};
  const popups = [];
  const requests = [];
  globalThis.document = {
    body: {
      dataset: {sitePhone: '+7 (900) 000-00-00', sitePhoneLink: '+79000000000'},
      insertAdjacentElement(position, popup) { popups.push(popup); },
    },
    addEventListener() {},
    removeEventListener() {},
    createElement() {
      return {
        set innerHTML(template) {
          const description = {textContent: null};
          this.firstElementChild = template.includes('class="popup popup--') ? {
            template,
            description,
            querySelector(selector) {
              return selector === '.popup__description' ? description : {addEventListener() {}};
            },
            remove() {},
          } : {className: 'request-form__error'};
        },
      };
    },
  };
  globalThis.FormData = class {
    constructor(form) { this.form = form; }
    entries() { return Object.entries({...this.form.values, place: this.form.place.value}); }
  };
  globalThis.fetch = async (url, options) => {
    requests.push({url, options});
    return typeof response === 'function' ? response() : response;
  };
  t.after(() => Object.assign(globalThis, previous));

  const button = {
    disabled: false,
    setAttribute() { this.disabled = true; },
    removeAttribute() { this.disabled = false; },
  };
  const form = {
    action: '/api/request',
    dataset: {name: 'Главная > форма заявки'},
    place: {value: ''},
    values: {name: 'Test request', phone: '+79000000000', agreement: '1', _token: 'test-token', website: ''},
    querySelector() { return button; },
    querySelectorAll() { return []; },
  };
  return {popups, requests, form, button, submit: () => handleFormSubmit({target: form, preventDefault() {}})};
}

function jsonResponse(status, data) {
  return {status, ok: status >= 200 && status < 300, json: async () => data, text: async () => JSON.stringify(data)};
}

test('HTTP 429 shows the wait message and preserves the form for retry', async t => {
  const message = 'Слишком много заявок. Повторите отправку через 42 сек.';
  const state = page(t, jsonResponse(429, {rateLimitError: message, retryAfter: 42}));
  const values = {...state.form.values};
  await state.submit();
  assert.equal(state.popups.length, 1);
  assert.equal(state.popups[0].description.textContent, message);
  assert.match(state.popups[0].template, /popup--error/);
  assert.equal(state.button.disabled, false);
  assert.deepEqual(state.form.values, values);
  const sent = JSON.parse(state.requests[0].options.body);
  assert.equal(sent._token, 'test-token');
  assert.equal(sent.place, 'Главная > форма заявки');
  assert.equal(state.requests[0].options.method, 'POST');
});

test('a custom rate limit message is inserted as text rather than HTML', async t => {
  const message = '<img src=x onerror=alert(1)>';
  const state = page(t, jsonResponse(429, {rateLimitError: message}));
  await state.submit();
  assert.equal(state.popups[0].description.textContent, message);
  assert.equal(state.popups[0].template.includes(message), false);
});

test('successful submissions still show the success popup and restore the submit button', async t => {
  const state = page(t, jsonResponse(200, {success: 'Заявка отправлена'}));
  await state.submit();
  assert.equal(state.popups.length, 1);
  assert.match(state.popups[0].template, /popup--success/);
  assert.equal(state.button.disabled, false);
});

test('notification errors keep the existing phone link in the generic error popup', async t => {
  const state = page(t, jsonResponse(200, {maxError: 'Notification failed'}));
  await state.submit();
  assert.match(state.popups[0].template, /popup--error/);
  assert.match(state.popups[0].template, /href="tel:\+79000000000"/);
  assert.equal(state.popups[0].description.textContent, null);
  assert.equal(state.button.disabled, false);
});

test('malformed rate limit responses, server errors and network errors fall back safely', async t => {
  const responses = [
    jsonResponse(429, null),
    {status: 429, ok: false, json: async () => { throw new SyntaxError('Not JSON'); }},
    {status: 500, ok: false, text: async () => 'private_database_details'},
    () => { throw new Error('Network failed'); },
  ];
  for (const response of responses) {
    await t.test('generic error', async subtest => {
      const state = page(subtest, response);
      await state.submit();
      assert.equal(state.popups.length, 1);
      assert.match(state.popups[0].template, /popup--error/);
      assert.match(state.popups[0].template, /href="tel:\+79000000000"/);
      assert.doesNotMatch(state.popups[0].template, /private_database_details/);
      assert.equal(state.button.disabled, false);
    });
  }
});
