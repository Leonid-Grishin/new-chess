import assert from 'node:assert/strict';
import test from 'node:test';
import {getNextListIndex} from '../../public/assets/admin/list-index.js';

function root(names) {
  return {querySelectorAll: () => names.map(name => ({name}))};
}

test('adding after deleting a middle row preserves the remaining rows', () => {
  const names = ['achievement[0][title]', 'achievement[2][id]', 'achievement[2][title]'];
  const index = getNextListIndex('achievement', root(names));

  assert.equal(index, 3);
  names.push(`achievement[${index}][title]`);
  assert.equal(new Set(names).size, names.length);
  assert.equal(getNextListIndex('achievement', root(names)), 4);
});

test('clearing every row allows adding the first row again', () => {
  assert.equal(getNextListIndex('slider', root([])), 0);
  assert.equal(getNextListIndex('slider', root(['slider[0][order]'])), 1);
  assert.equal(getNextListIndex('slider', root([])), 0);
});

test('each camp and teacher list keeps its own sparse indices', () => {
  const lists = ['achievement', 'campPrices', 'campPriceIncludes', 'campEducations', 'campMeals', 'campActivities', 'campFeatures', 'slider', 'hiddenSliders'];

  for (const name of lists) {
    assert.equal(getNextListIndex(name, root([
      `${name}[0][id]`, `${name}[7][order]`, 'anotherList[100][id]',
    ])), 8, name);
  }
});

test('nested photo labels use indices belonging to their own feature', () => {
  const fields = root([
    'campFeatures[2][items][0][id]',
    'campFeatures[2][items][4][title]',
    'campFeatures[9][items][100][title]',
  ]);

  assert.equal(getNextListIndex('campFeatures[2][items]', fields), 5);
  assert.equal(getNextListIndex('campFeatures[9][items]', fields), 101);
  assert.equal(getNextListIndex('campFeatures[3][items]', fields), 0);
});
