/**
 * @file
 * Starts the Bootstrap carousels, including those added after page load.
 *
 * Arrow clicks slide faster than autoplay, through the is-quick class.
 */
((Drupal, once, bootstrap) => {
  Drupal.behaviors.coveCarousel = {
    attach(context) {
      once('cove-carousel', '.cove-carousel', context).forEach((element) => {
        // Pointerdown comes before click, so the class is set before the slide starts.
        element.addEventListener('pointerdown', (event) => {
          if (!event.target.closest('[data-bs-slide]')) {
            return;
          }
          element.classList.add('is-quick');
          // A press released off the arrow does not slide.
          const release = (upEvent) => {
            if (upEvent.type === 'pointercancel' || !upEvent.target.closest('[data-bs-slide]')) {
              element.classList.remove('is-quick');
            }
          };
          document.addEventListener('pointerup', release, { once: true });
          document.addEventListener('pointercancel', release, { once: true });
        });
        element.addEventListener('slid.bs.carousel', () => {
          element.classList.remove('is-quick');
        });
        bootstrap.Carousel.getOrCreateInstance(element);
      });
    },
  };
})(Drupal, once, bootstrap);
