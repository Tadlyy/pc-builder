document.addEventListener('DOMContentLoaded', () => {
    const carousel = document.querySelector('[data-build-carousel]');
    const slides = carousel ? Array.from(carousel.querySelectorAll('[data-carousel-slide]')) : [];
    const indicators = carousel ? Array.from(carousel.querySelectorAll('[data-carousel-indicator]')) : [];

    if (slides.length > 1) {
        let activeIndex = 0;
        let timer;
        let isPaused = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const toggle = carousel.querySelector('[data-carousel-toggle]');

        if (toggle && isPaused) {
            toggle.setAttribute('aria-pressed', 'true');
            toggle.textContent = 'Fortsetzen';
        }

        const showSlide = (index) => {
            activeIndex = (index + slides.length) % slides.length;

            slides.forEach((slide, slideIndex) => {
                const isActive = slideIndex === activeIndex;
                slide.hidden = !isActive;
                slide.setAttribute('aria-hidden', String(!isActive));
                slide.classList.toggle('is-active', isActive);
            });

            indicators.forEach((indicator, indicatorIndex) => {
                indicator.setAttribute('aria-current', String(indicatorIndex === activeIndex));
            });
        };

        const startTimer = () => {
            window.clearInterval(timer);

            if (!isPaused && !document.hidden) {
                timer = window.setInterval(() => showSlide(activeIndex + 1), 20000);
            }
        };

        carousel.querySelector('[data-carousel-next]')?.addEventListener('click', () => {
            showSlide(activeIndex + 1);
            startTimer();
        });

        carousel.querySelector('[data-carousel-previous]')?.addEventListener('click', () => {
            showSlide(activeIndex - 1);
            startTimer();
        });

        indicators.forEach((indicator, index) => {
            indicator.addEventListener('click', () => {
                showSlide(index);
                startTimer();
            });
        });

        toggle?.addEventListener('click', () => {
            isPaused = !isPaused;
            toggle.setAttribute('aria-pressed', String(isPaused));
            toggle.textContent = isPaused ? 'Fortsetzen' : 'Pausieren';
            startTimer();
        });

        document.addEventListener('visibilitychange', () => {
            startTimer();
        });

        startTimer();
    }

    document.querySelectorAll('[data-build-completion]').forEach((form) => {
        const status = form.querySelector('[data-completion-select]');
        const photo = form.querySelector('[data-completion-photo]');
        const preview = form.querySelector('[data-photo-preview]');
        const previewImage = form.querySelector('[data-photo-preview-image]');
        const currentPhoto = document.querySelector('[data-current-photo]');
        let previewUrl;

        const clearPreview = () => {
            if (previewUrl) {
                URL.revokeObjectURL(previewUrl);
                previewUrl = undefined;
            }

            preview?.setAttribute('hidden', '');
            if (currentPhoto) {
                currentPhoto.hidden = false;
            }
        };

        if (status && photo) {
            const updatePhotoInput = () => {
                const isComplete = status.value === '1';
                photo.disabled = !isComplete;
                photo.closest('[data-photo-field]')?.classList.toggle('hidden', !isComplete);

                if (!isComplete) {
                    photo.value = '';
                    clearPreview();
                }
            };

            status.addEventListener('change', updatePhotoInput);
            updatePhotoInput();
        }

        photo?.addEventListener('change', () => {
            const selectedFile = photo.files?.[0];
            clearPreview();

            if (!selectedFile || !selectedFile.type.startsWith('image/')) {
                return;
            }

            previewUrl = URL.createObjectURL(selectedFile);
            if (previewImage) {
                previewImage.src = previewUrl;
            }
            preview?.removeAttribute('hidden');

            if (currentPhoto) {
                currentPhoto.hidden = true;
            }
        });
    });
});
