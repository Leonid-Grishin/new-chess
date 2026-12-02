import assert from 'node:assert/strict';
import test from 'node:test';
import {buttonModalClickHandler} from '../../resources/js/src/modal-button-click-handler.js';

class EventTargetStub {
  handlers = new Map();

  addEventListener(type, handler) {
    if (!this.handlers.has(type)) this.handlers.set(type, new Set());
    this.handlers.get(type).add(handler);
  }

  removeEventListener(type, handler) {
    this.handlers.get(type)?.delete(handler);
  }

  dispatch(type, properties = {}) {
    for (const handler of [...(this.handlers.get(type) ?? [])]) {
      handler.call(this, {target: this, ...properties});
    }
  }

  listenerCount(type) {
    return this.handlers.get(type)?.size ?? 0;
  }
}

function page(t) {
  const previousDocument = globalThis.document;
  const previousWindow = globalThis.window;
  globalThis.document = new EventTargetStub();
  document.body = {style: {paddingRight: '7px', overflow: 'auto', overflowX: 'auto', overflowY: 'scroll'}, offsetWidth: 980};
  globalThis.window = {innerWidth: 1000, onclick() {}};
  t.after(() => {
    document.dispatch('keydown', {key: 'Escape'});
    globalThis.document = previousDocument;
    globalThis.window = previousWindow;
  });
}

function modal(label = 'Записаться на занятие', description = 'записаться на бесплатное пробное занятие') {
  const form = {dataset: {name: ''}};
  const submit = {textContent: label};
  const subtitle = {textContent: description};
  const close = new EventTargetStub();
  const element = Object.assign(new EventTargetStub(), {
    style: {display: 'none'},
    querySelector(selector) {
      return {
        '.request-form': form,
        '.request-form__button': submit,
        '.modal-request__close-button': close,
        '.modal-request__subtitle': subtitle,
      }[selector];
    },
  });
  return {element, form, submit, close, subtitle};
}

function click(item, source, target = null) {
  const button = {dataset: source === undefined ? {} : {name: source}};
  buttonModalClickHandler(item.element, {currentTarget: button, target: target ?? button});
}

test('clicking the nested word uses the source from the button handling the event', t => {
  page(t);
  const item = modal();
  click(item, 'Главная > первый экран', {dataset: {}});
  assert.equal(item.form.dataset.name, 'Главная > первый экран');
  assert.equal(item.submit.textContent, 'Записаться на занятие');
  click(item, 'Школа > акции > скидка после пробного', {dataset: {name: 'Wrong nested source'}});
  assert.equal(item.form.dataset.name, 'Школа > акции > скидка после пробного');
});

test('book order followed by a lesson restores the original label on every reopening', t => {
  page(t);
  const item = modal();
  for (let i = 0; i < 2; i++) {
    click(item, 'Заказать книгу', {dataset: {}});
    assert.equal(item.submit.textContent, 'Заказать');
    assert.equal(item.form.dataset.name, 'Заказать книгу');
    assert.equal(item.subtitle.textContent, 'заказать учебное пособие по шахматам');
    item.close.dispatch('click');
    assert.equal(item.element.style.display, 'none');
    click(item, 'Главная > Цены > записаться на пробное');
    assert.equal(item.submit.textContent, 'Записаться на занятие');
    assert.equal(item.subtitle.textContent, 'записаться на бесплатное пробное занятие');
    assert.equal(item.form.dataset.name, 'Главная > Цены > записаться на пробное');
    assert.equal(item.element.style.display, 'block');
    item.close.dispatch('click');
  }
});

test('each modal retains its own original label including the camp callback form', t => {
  page(t);
  const lesson = modal();
  const camp = modal('Перезвоните мне', 'узнать подробнее о лагере');
  click(lesson, 'Заказать книгу');
  click(camp, 'Заказать книгу');
  click(lesson, 'Школа > главный экран');
  click(camp, 'Лагерь > главный экран');
  assert.equal(lesson.submit.textContent, 'Записаться на занятие');
  assert.equal(camp.submit.textContent, 'Перезвоните мне');
  assert.equal(lesson.subtitle.textContent, 'записаться на бесплатное пробное занятие');
  assert.equal(camp.subtitle.textContent, 'узнать подробнее о лагере');
  assert.equal(camp.form.dataset.name, 'Лагерь > главный экран');
});

test('a button without source data clears the previous book source and label', t => {
  page(t);
  const item = modal();
  click(item, 'Заказать книгу');
  click(item, undefined, {dataset: {name: 'Wrong nested source'}});
  assert.equal(item.form.dataset.name, '');
  assert.equal(item.submit.textContent, 'Записаться на занятие');
});

test('all closing methods remove their listeners and restore original page styles', t => {
  page(t);
  const item = modal();
  const originalStyles = {...document.body.style};
  const originalWindowClick = window.onclick;
  const waysToClose = [
    () => document.dispatch('keydown', {key: 'Escape'}),
    () => item.close.dispatch('click'),
    () => item.element.dispatch('click'),
  ];
  for (const close of waysToClose) {
    click(item, 'Главная > первый экран');
    assert.equal(document.listenerCount('keydown'), 1);
    assert.equal(item.element.listenerCount('click'), 1);
    assert.equal(item.close.listenerCount('click'), 1);
    assert.equal(document.body.style.overflow, 'hidden');
    close();
    assert.equal(item.element.style.display, 'none');
    assert.equal(document.listenerCount('keydown'), 0);
    assert.equal(item.element.listenerCount('click'), 0);
    assert.equal(item.close.listenerCount('click'), 0);
    assert.deepEqual(document.body.style, originalStyles);
    assert.equal(window.onclick, originalWindowClick);
  }
});

test('repeated openings keep one active Escape listener and release it after closing', t => {
  page(t);
  const item = modal();
  const originalStyles = {...document.body.style};
  for (let i = 0; i < 10; i++) {
    click(item, i % 2 ? 'Заказать книгу' : 'Главная > первый экран');
    assert.equal(document.listenerCount('keydown'), 1);
    assert.equal(item.close.listenerCount('click'), 1);
    assert.equal(item.element.listenerCount('click'), 1);
  }
  document.dispatch('keydown', {key: 'Escape'});
  assert.equal(document.listenerCount('keydown'), 0);
  assert.equal(item.element.style.display, 'none');
  assert.deepEqual(document.body.style, originalStyles);
});

test('clicking inside the form or pressing another key does not close it', t => {
  page(t);
  const item = modal();
  click(item, 'Заказать книгу');
  item.element.dispatch('click', {target: item.form});
  document.dispatch('keydown', {key: 'Enter'});
  assert.equal(item.element.style.display, 'block');
  assert.equal(document.listenerCount('keydown'), 1);
});

test('opening another modal closes the previous one without leaving the page locked', t => {
  page(t);
  const lesson = modal();
  const camp = modal('Перезвоните мне', 'узнать подробнее о лагере');
  const originalStyles = {...document.body.style};
  click(lesson, 'Заказать книгу');
  click(camp, 'Лагерь > главный экран');
  assert.equal(lesson.element.style.display, 'none');
  assert.equal(lesson.element.listenerCount('click'), 0);
  assert.equal(camp.element.style.display, 'block');
  assert.equal(document.listenerCount('keydown'), 1);
  camp.close.dispatch('click');
  assert.deepEqual(document.body.style, originalStyles);
  assert.equal(document.listenerCount('keydown'), 0);
});
