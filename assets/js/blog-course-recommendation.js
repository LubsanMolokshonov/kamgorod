(() => {
    const block = document.querySelector('[data-blog-course-recommendation]');
    if (!block) return;

    const article = block.dataset.blogCourseRecommendation;

    function track(event, destination) {
        if (typeof window.ym !== 'function') return;
        const recommendation = { article, event };
        if (destination) recommendation.destination = destination;
        window.ym(106465857, 'params', { blog_course_recommendation: recommendation });
    }

    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver((entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                track('view');
                observer.disconnect();
            }
        }, { threshold: 0.25 });
        observer.observe(block);
    }

    block.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        if (link) track('click', link.pathname);
    });
})();
