const defaultButtonLabels = new WeakMap();

const buttonModalClickHandler = function(modalElement, evt) {
  const pageBodyElement = document.body;
  const bodyPaddingRightValue = window.innerWidth - pageBodyElement.offsetWidth + 'px';
  const source = evt.currentTarget.dataset.name ?? '';
  const submitButton = modalElement.querySelector('.request-form__button');
  if (!defaultButtonLabels.has(submitButton)) {
    defaultButtonLabels.set(submitButton, submitButton.textContent);
  }
  submitButton.textContent = source === 'Заказать книгу' ? 'Заказать' : defaultButtonLabels.get(submitButton);

  pageBodyElement.style.paddingRight = bodyPaddingRightValue;
  modalElement.style.display = 'block';
  pageBodyElement.style.overflowY = 'hidden';
  pageBodyElement.style.overflow = 'hidden';
  modalElement.querySelector('.request-form').dataset.name = source;
  const modalRequestClose = modalElement.querySelector('.modal-request__close-button');

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      modalElement.style.display = 'none';
      pageBodyElement.style.overflowY = 'visible';
      pageBodyElement.style.paddingRight = '0';
    }
  })

  window.onclick = function (event) {
    if (event.target === modalElement) {
      modalElement.style.display = 'none';
      pageBodyElement.style.overflowY = 'visible';
      pageBodyElement.style.paddingRight = '0';
    }
  }

  modalRequestClose.onclick = function () {
    modalElement.style.display = 'none';
    pageBodyElement.style.overflowY = 'visible';
    pageBodyElement.style.paddingRight = '0';
  }
}

export {buttonModalClickHandler};
