window.starsArt = (() => {
    const create = (parent, tag, cls, text) => {
        const node = document.createElement(tag);
        if (cls) node.className = cls;
        if (text != null) node.textContent = text;
        parent.append(node);
        return node;
    };
    function image(parent, src, cls, fallback) {
        if (!src) return fallback?.();
        const img = create(parent, 'img', cls);
        img.alt = '';
        img.onerror = () => { img.remove(); fallback?.(); };
        img.src = src;
        return img;
    }
    const observer = window.IntersectionObserver && new IntersectionObserver(entries => {
        for (const entry of entries) entry.target.classList.toggle('offscreen', !entry.isIntersecting);
    });
    const visibility = () => document.documentElement.classList.toggle('paused', document.hidden);
    document.addEventListener('visibilitychange', visibility);
    visibility();

    function compose(container, slots) {
        container.replaceChildren();
        container.classList.add('look');
        image(container, slots.background, 'scenery');
        const effect = slots.effect_key;
        if (['stars','water','dust','mars','forest','neon','bubbles','aurora'].includes(effect)) {
            const fx = create(container, 'div', 'fx ' + effect);
            fx.setAttribute('aria-hidden', 'true');
            if (effect !== 'aurora') {
                [9, 28, 63, 81, 94, 46, 17, 73].forEach((x, i) => {
                    const particle = create(fx, 'i');
                    particle.style.left = x + '%';
                    const low = ['water','bubbles','forest'].includes(effect);
                    particle.style.top = ((low ? 74 : effect === 'neon' ? 36 : 6) + i * 13 % (low ? 23 : 34)) + '%';
                    particle.style.animationDelay = -i * 1.3 + 's';
                    particle.style.animationDuration = 4 + (i % 5) + 's';
                });
            }
        }
        const medal = create(container, 'div', 'medal');
        const cut = create(medal, 'div', 'cut');
        image(cut, slots.avatar, '', () => cut.classList.add('silhouette'));
        image(medal, slots.frame);
        observer?.observe(container);
    }

    function cover(container, layers, name, caption) {
        container.replaceChildren();
        container.classList.add('panorama');
        image(container, layers.background, 'scene');
        image(container, layers.avatar, 'hero');
        const text = create(container, 'span', 'caption');
        create(text, 'strong', '', name);
        create(text, 'small', '', caption);
    }
    return {compose, cover, image, create};
})();
