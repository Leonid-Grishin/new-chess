const defaultModalTexts = new WeakMap();
let closeActiveModal = null;

const buttonModalClickHandler = function(modalElement, evt) {
  closeActiveModal?.();
  const pageBodyElement = document.body;
  const bodyPaddingRightValue = window.innerWidth - pageBodyElement.offsetWidth + 'px';
  const source = evt.currentTarget.dataset.name ?? '';
  const submitButton = modalElement.querySelector('.request-form__button');
  const subtitle = modalElement.querySelector('.modal-request__subtitle');
  if (!defaultModalTexts.has(modalElement)) {
    defaultModalTexts.set(modalElement, {button: submitButton.textContent, subtitle: subtitle.textContent});
  }
  const defaults = defaultModalTexts.get(modalElement);
  const isBook = source === 'Заказать книгу';
  submitButton.textContent = isBook ? 'Заказать' : defaults.button;
  subtitle.textContent = isBook ? 'заказать учебное пособие по шахматам' : defaults.subtitle;

  const previousStyles = {
    paddingRight: pageBodyElement.style.paddingRight,
    overflow: pageBodyElement.style.overflow,
    overflowX: pageBodyElement.style.overflowX,
    overflowY: pageBodyElement.style.overflowY,
  };

  pageBodyElement.style.paddingRight = bodyPaddingRightValue;
  modalElement.style.display = 'block';
  pageBodyElement.style.overflowY = 'hidden';
  pageBodyElement.style.overflow = 'hidden';
  modalElement.querySelector('.request-form').dataset.name = source;
  const modalRequestClose = modalElement.querySelector('.modal-request__close-button');

  const closeModal = () => {
    modalElement.style.display = 'none';
    Object.assign(pageBodyElement.style, previousStyles);
    document.removeEventListener('keydown', onKeyDown);
    modalElement.removeEventListener('click', onBackdropClick);
    modalRequestClose.removeEventListener('click', closeModal);
    if (closeActiveModal === closeModal) {
      closeActiveModal = null;
    }
  };

  const onKeyDown = (e) => {
    if (e.key === 'Escape') {
      closeModal();
    }
  };

  const onBackdropClick = (event) => {
    if (event.target === modalElement) {
      closeModal();
    }
  };

  document.addEventListener('keydown', onKeyDown);
  modalElement.addEventListener('click', onBackdropClick);
  modalRequestClose.addEventListener('click', closeModal);
  closeActiveModal = closeModal;
}

export {buttonModalClickHandler};
