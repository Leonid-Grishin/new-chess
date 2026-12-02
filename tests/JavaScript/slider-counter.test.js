import assert from 'node:assert/strict';
import test from 'node:test';
import {bindSliderCounter} from '../../resources/js/src/slider-counter.js';

function slider(count, selector = '.counter') {
    const current = {textContent: ''};
    const total = {textContent: ''};
    const counter = {
        querySelector: name => name === '.slider-number__wrapper' ? current : total,
    };
    const element = {
        children: Array(count),
        closest: () => ({querySelector: name => name === selector ? counter : null}),
        handlers: {},
    };
    return {element, value: () => `${current.textContent}/${total.textContent}`};
}

function collection(...sliders) {
    return {
        each(handler) {
            sliders.forEach(({element}, index) => handler.call(element, index, element));
            return this;
        },
        on(events, handler) {
            for (const {element} of sliders) {
                for (const event of events.split(' ')) element.handlers[event] = handler;
            }
            return this;
        },
    };
}

function trigger(slider, event, slick, currentSlide) {
    slider.element.handlers[event].call(slider.element, {type: event}, slick, currentSlide);
}

test('prices and education levels update independently', () => {
    const prices = slider(4, '.lessons-price__slide-number');
    const levels = slider(6, '.education-level__slider-number');
    bindSliderCounter(collection(prices), '.lessons-price__slide-number');
    bindSliderCounter(collection(levels), '.education-level__slider-number');
    assert.equal(prices.value(), '1/4');
    assert.equal(levels.value(), '1/6');

    trigger(prices, 'afterChange', {slideCount: 4, currentSlide: 0}, 2);
    assert.equal(prices.value(), '3/4');
    assert.equal(levels.value(), '1/6');
    trigger(levels, 'afterChange', {slideCount: 6, currentSlide: 0}, 4);
    assert.equal(prices.value(), '3/4');
    assert.equal(levels.value(), '5/6');
});

test('identical slider types in different sections keep separate counters', () => {
    const first = slider(3);
    const second = slider(7);
    bindSliderCounter(collection(first, second), '.counter');
    trigger(second, 'afterChange', {slideCount: 7}, 6);
    assert.equal(first.value(), '1/3');
    assert.equal(second.value(), '7/7');
});

test('initialization and reinitialization use the actual slide count and current position', () => {
    const item = slider(1);
    bindSliderCounter(collection(item), '.counter');
    assert.equal(item.value(), '1/1');
    trigger(item, 'init', {slideCount: 5, currentSlide: 2});
    assert.equal(item.value(), '3/5');
    trigger(item, 'reInit', {slideCount: 1, currentSlide: 0});
    assert.equal(item.value(), '1/1');
    trigger(item, 'reInit', {slideCount: 0, currentSlide: 0});
    assert.equal(item.value(), '0/0');
});

test('empty lists and pages without a corresponding counter are supported', () => {
    const empty = slider(0);
    bindSliderCounter(collection(empty), '.counter');
    assert.equal(empty.value(), '0/0');
    assert.doesNotThrow(() => bindSliderCounter(collection(), '.counter'));
    assert.doesNotThrow(() => {
        bindSliderCounter(collection(empty), '.missing-counter');
        trigger(empty, 'init', {slideCount: 0, currentSlide: 0});
    });
});
