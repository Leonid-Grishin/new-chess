export function getNextListIndex(prefix, root = document) {
  const fieldPrefix = `${prefix}[`;

  return Array.from(root.querySelectorAll('[name]')).reduce((next, field) => {
    if (!field.name.startsWith(fieldPrefix)) {
      return next;
    }

    const index = Number(field.name.slice(fieldPrefix.length).split(']')[0]);

    return Number.isInteger(index) && index >= 0 ? Math.max(next, index + 1) : next;
  }, 0);
}
