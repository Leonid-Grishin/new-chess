import {createElement} from "../src/utils.js";
import {getSitePhone} from "../src/site-settings.js";

export default class PopupView {
  #element = null;
  isSuccess;

  constructor(isSuccess = true) {
    this.isSuccess = isSuccess;
  }

  get element() {
    if (!this.#element) {
      this.#element = createElement(createPopupViewTemplate(this.isSuccess));
    }

    return this.#element;
  }
}

function createPopupViewTemplate(isSuccess) {
  const phone = getSitePhone();
  return (`
    <div class="popup popup--${isSuccess ? 'success' : 'error' }">
      <p class="popup__title">${isSuccess ? 'Спасибо!' : 'Ошибка!' }</p>
      <p class="popup__description">${isSuccess ? 'Ваша заявка принята. <br>Мы свяжемся с вами в ближайшее время!' : `Что-то пошло не так. Лучше позвоните нам по телефону <a class="popup__telephone" href="${phone.link}">${phone.text}</a>` }</p>
      <button class="popup__button button button--primary" type="button">Хорошо</button>
    </div>
        `);
}
