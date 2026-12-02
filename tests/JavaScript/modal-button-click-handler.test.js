import assert from 'node:assert/strict';
import test from 'node:test';
import {buttonModalClickHandler} from '../../resources/js/src/modal-button-click-handler.js';

function page(t) {
  const previousDocument = globalThis.document;
  const previousWindow = globalThis.window;
  globalThis.document = {
    body: {style: {}, offsetWidth: 980},
    addEventListener() {},
  };
  globalThis.window = {innerWidth: 1000};
  t.after(() => {
    globalThis.document = previousDocument;
    globalThis.window = previousWindow;
  });
}

function modal(label = 'Записаться на занятие') {
  const form = {dataset: {name: ''}};
  const submit = {textContent: label};
  const close = {};
  const element = {
    style: {},
    querySelector(selector) {
      return {
        '.request-form': form,
        '.request-form__button': submit,
        '.modal-request__close-button': close,
      }[selector];
    },
  };
  return {element, form, submit, close};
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
    item.close.onclick();
    assert.equal(item.element.style.display, 'none');
    click(item, 'Главная > Цены > записаться на пробное');
    assert.equal(item.submit.textContent, 'Записаться на занятие');
    assert.equal(item.form.dataset.name, 'Главная > Цены > записаться на пробное');
    assert.equal(item.element.style.display, 'block');
    item.close.onclick();
  }
});

test('each modal retains its own original label including the camp callback form', t => {
  page(t);
  const lesson = modal();
  const camp = modal('Перезвоните мне');
  click(lesson, 'Заказать книгу');
  click(camp, 'Заказать книгу');
  click(lesson, 'Школа > главный экран');
  click(camp, 'Лагерь > главный экран');
  assert.equal(lesson.submit.textContent, 'Записаться на занятие');
  assert.equal(camp.submit.textContent, 'Перезвоните мне');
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
