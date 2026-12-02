function updateCounter(slider, selector, total, currentSlide) {
    const counter = slider.closest('section')?.querySelector(selector);
    if (!counter) {
        return;
    }

    counter.querySelector('.slider-number__wrapper').textContent = String(total > 0 ? currentSlide + 1 : 0);
    counter.querySelector('.slider-number__total').textContent = String(total);
}

export function bindSliderCounter(sliders, selector) {
    sliders.each(function () {
        updateCounter(this, selector, this.children.length, 0);
    });

    sliders.on('init reInit afterChange', function (event, slick, currentSlide) {
        updateCounter(this, selector, slick.slideCount, currentSlide ?? slick.currentSlide ?? 0);
    });
}
