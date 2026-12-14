/* redesign.js — интерактивность для редизайна главной и каталога конкурсов */
(function () {
  'use strict';

  /* ---- Scroll-reveal ---- */
  var prefersReduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (!prefersReduced) {
    document.documentElement.classList.add('has-reveal');
    var revealEls = document.querySelectorAll('.reveal, .reveal-stagger');
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (e) {
        if (e.isIntersecting) { e.target.classList.add('in'); io.unobserve(e.target); }
      });
    }, { threshold: 0.05, rootMargin: '0px 0px -40px 0px' });
    revealEls.forEach(function (el) { io.observe(el); });

    function flushVisible() {
      var vh = window.innerHeight || document.documentElement.clientHeight;
      revealEls.forEach(function (el) {
        if (el.classList.contains('in')) return;
        var r = el.getBoundingClientRect();
        if (r.top < vh && r.bottom > 0) { el.classList.add('in'); io.unobserve(el); }
      });
    }
    window.addEventListener('load', flushVisible);
    setTimeout(flushVisible, 100);
    setTimeout(flushVisible, 600);
  }

  /* ---- FAQ ---- */
  document.querySelectorAll('.rd-faq-item .rd-faq-q').forEach(function (q) {
    q.addEventListener('click', function () {
      var item = q.closest('.rd-faq-item');
      var wasOpen = item.classList.contains('open');
      document.querySelectorAll('.rd-faq-item').forEach(function (i) { i.classList.remove('open'); });
      if (!wasOpen) item.classList.add('open');
    });
  });

  /* ---- Табы + рендер предложений ---- */
  var tabsBar = document.getElementById('rdTabsBar');
  var offersGrid = document.getElementById('rdOffersGrid');
  if (tabsBar && offersGrid && typeof window.rdOffersData !== 'undefined') {
    var allLinks = {
      kursy: { url: '/kursy/', label: 'Все курсы' },
      konk:  { url: '/konkursy/', label: 'Все конкурсы' },
      veb:   { url: '/vebinary/', label: 'Все вебинары' },
      ol:    { url: '/olimpiady/', label: 'Все олимпиады' },
      pub:   { url: '/zhurnal/', label: 'Все публикации' }
    };
    function renderOffers(key) {
      var items = (window.rdOffersData[key] || []).slice(0, 5);
      offersGrid.innerHTML = '';
      items.forEach(function (o, i) {
        var el = document.createElement('a');
        el.className = 'rd-offer';
        el.href = o.url || '#';
        el.style.opacity = '0';
        el.style.transform = 'translateY(8px)';
        el.innerHTML =
          '<span class="rd-offer-tag' + (o.free ? ' free' : '') + '">' + escHtml(o.tag) + '</span>' +
          '<h4>' + escHtml(o.title) + '</h4>' +
          '<div class="rd-offer-meta">' + escHtml(o.meta) + '</div>' +
          '<div class="rd-offer-foot">' +
            '<div class="rd-offer-price' + (o.free ? ' free' : '') + '">' + escHtml(o.price) + '</div>' +
            '<div class="rd-offer-cta">' + (key === 'pub' ? 'Читать' : 'Подробнее') + ' →</div>' +
          '</div>';
        offersGrid.appendChild(el);
        setTimeout(function () {
          el.style.transition = 'opacity .35s, transform .35s';
          el.style.opacity = '1';
          el.style.transform = 'none';
        }, i * 50);
      });

      var allCfg = allLinks[key];
      if (allCfg) {
        var allEl = document.createElement('a');
        allEl.className = 'rd-offer rd-offer-all';
        allEl.href = allCfg.url;
        allEl.style.opacity = '0';
        allEl.style.transform = 'translateY(8px)';
        allEl.innerHTML =
          '<div class="rd-offer-all-arrow">→</div>' +
          '<h4>' + escHtml(allCfg.label) + '</h4>' +
          '<div class="rd-offer-all-sub">Посмотреть весь каталог</div>';
        offersGrid.appendChild(allEl);
        setTimeout(function () {
          allEl.style.transition = 'opacity .35s, transform .35s';
          allEl.style.opacity = '1';
          allEl.style.transform = 'none';
        }, items.length * 50);
      }
    }

    function escHtml(str) {
      if (!str) return '';
      return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
    }

    var firstTab = tabsBar.querySelector('.rd-tab');
    if (firstTab) renderOffers(firstTab.dataset.tab);

    tabsBar.addEventListener('click', function (e) {
      var t = e.target.closest('.rd-tab');
      if (!t) return;
      tabsBar.querySelectorAll('.rd-tab').forEach(function (x) { x.classList.remove('active'); });
      t.classList.add('active');
      renderOffers(t.dataset.tab);
    });
  }

  /* ---- Мобильное меню ---- */
  var menuBtn = document.getElementById('rdMenuBtn');
  var menuClose = document.getElementById('rdMenuClose');
  var mobileMenu = document.getElementById('rdMobileMenu');
  if (menuBtn && menuClose && mobileMenu) {
    var menuBreakpoint = window.matchMedia('(max-width: 1390px)');
    menuBtn.addEventListener('click', function () {
      mobileMenu.showModal();
      menuBtn.setAttribute('aria-expanded', 'true');
    });
    menuClose.addEventListener('click', function () { mobileMenu.close(); });
    mobileMenu.addEventListener('click', function (e) {
      if (e.target === mobileMenu) mobileMenu.close();
    });
    mobileMenu.addEventListener('close', function () {
      menuBtn.setAttribute('aria-expanded', 'false');
      if (menuBreakpoint.matches) {
        menuBtn.focus();
      } else {
        document.querySelector('.rd-nav-links > a').focus();
      }
    });
    menuBreakpoint.addEventListener('change', function (e) {
      if (!e.matches && mobileMenu.open) mobileMenu.close();
    });
  }

  /* ---- Поиск по конкурсам, олимпиадам и курсам ---- */
  var searchWrap = document.getElementById('rdGlobalSearch');
  var searchToggle = document.getElementById('rdSearchToggle');
  var searchDd = document.getElementById('rdSearchDd');
  var searchInput = document.getElementById('rdSearchInput');
  var searchHeading = document.getElementById('rdSearchHeading');
  var searchStatus = document.getElementById('rdSearchStatus');
  var searchOptions = document.getElementById('rdSearchOptions');
  var searchRetry = document.getElementById('rdSearchRetry');
  if (searchWrap && searchToggle && searchDd && searchInput && searchHeading && searchStatus && searchOptions && searchRetry) {
    var searchBreakpoint = window.matchMedia('(max-width: 980px)');
    var searchTimer = null;
    var searchAbort = null;
    var quickLinks = Array.from(searchOptions.children);
    var activeIndex = -1;

    function trackMobileSearch(goal) {
      if (searchBreakpoint.matches && !searchDd.hidden && typeof window.ym === 'function') {
        window.ym(106465857, 'reachGoal', goal);
      }
    }

    function setActive(index) {
      activeIndex = index;
      Array.from(searchOptions.children).forEach(function (option, i) {
        option.setAttribute('aria-selected', String(i === index));
      });
      var option = searchOptions.children[index];
      if (option) {
        searchInput.setAttribute('aria-activedescendant', option.id);
        option.scrollIntoView({ block: 'nearest', inline: 'nearest' });
      } else {
        searchInput.removeAttribute('aria-activedescendant');
      }
    }

    function openSearchSuggestions() {
      searchDd.hidden = false;
      searchInput.setAttribute('aria-expanded', 'true');
    }

    function closeSearch(restoreFocus) {
      searchDd.hidden = true;
      searchInput.setAttribute('aria-expanded', 'false');
      searchToggle.setAttribute('aria-expanded', 'false');
      searchWrap.classList.remove('is-mobile-open');
      setActive(-1);
      if (restoreFocus) searchToggle.focus();
    }

    function renderSearch(heading, options, status, retry) {
      setActive(-1);
      searchHeading.hidden = !heading;
      searchHeading.textContent = heading;
      searchOptions.replaceChildren(...options);
      searchStatus.classList.toggle('rd-search-announcement', Boolean(heading && status));
      searchStatus.textContent = status;
      searchRetry.hidden = !retry;
    }

    function makeSearchOption(item, index) {
      if (typeof item.url !== 'string' || !item.url.startsWith('/')) return null;
      var destination = new URL(item.url, location.origin);
      if (destination.origin !== location.origin) return null;
      var option = document.createElement('a');
      option.className = 'rd-sd-item';
      option.href = destination.href;
      option.id = 'rdSearchResult' + index;
      option.tabIndex = -1;
      option.setAttribute('role', 'option');
      option.setAttribute('aria-selected', 'false');
      option.dataset.searchResult = 'true';
      var icon = document.createElement('span');
      icon.className = 'ico';
      icon.setAttribute('aria-hidden', 'true');
      icon.textContent = ({ olympiad: '🎓', course: '📚' })[item.type] || '🏆';
      var info = document.createElement('span');
      var title = document.createElement('span');
      title.className = 't';
      if (item.highlight) {
        // SearchService экранирует текст и добавляет только теги <mark>.
        title.innerHTML = item.highlight;
      } else {
        title.textContent = item.title;
      }
      var subtitle = document.createElement('span');
      subtitle.className = 's';
      subtitle.textContent = [item.categoryLabel, item.price].filter(Boolean).join(' · ');
      info.append(title, subtitle);
      option.append(icon, info);
      return option;
    }

    function doSearch(query) {
      searchTimer = null;
      var request = new AbortController();
      searchAbort = request;
      fetch('/ajax/search-competitions.php?q=' + encodeURIComponent(query) + '&limit=8', { signal: request.signal })
        .then(function (response) {
          if (!response.ok) throw new Error('HTTP ' + response.status);
          return response.json();
        })
        .then(function (data) {
          if (request.signal.aborted) return;
          if (!data || !data.success || !Array.isArray(data.results)) throw new Error('Некорректный ответ поиска');
          var options = data.results.map(makeSearchOption).filter(Boolean);
          if (options.length) {
            renderSearch('Результаты поиска', options, 'Найдено: ' + options.length, false);
          } else {
            renderSearch('', [], 'По запросу «' + query + '» ничего не найдено. Попробуйте изменить запрос.', false);
            trackMobileSearch('mobile_search_empty');
          }
        })
        .catch(function () {
          if (request.signal.aborted) return;
          renderSearch('', [], 'Поиск временно недоступен. Попробуйте ещё раз.', true);
          trackMobileSearch('mobile_search_error');
        });
    }

    function scheduleSearch(delay) {
      var query = searchInput.value.trim();
      clearTimeout(searchTimer);
      if (searchAbort) searchAbort.abort();
      if (query.length < 2) {
        renderSearch('Быстрые переходы', quickLinks, '', false);
        return;
      }
      renderSearch('', [], 'Поиск…', false);
      searchTimer = setTimeout(function () { doSearch(query); }, delay);
    }

    searchToggle.addEventListener('click', function () {
      if (searchWrap.classList.contains('is-mobile-open')) {
        closeSearch(true);
        return;
      }
      searchWrap.classList.add('is-mobile-open');
      searchToggle.setAttribute('aria-expanded', 'true');
      searchInput.focus();
      trackMobileSearch('mobile_search_open');
    });
    searchBreakpoint.addEventListener('change', function () { closeSearch(false); });
    searchInput.addEventListener('focus', openSearchSuggestions);
    searchInput.addEventListener('click', openSearchSuggestions);
    searchInput.addEventListener('input', function (e) {
      if (e.isComposing) return;
      openSearchSuggestions();
      scheduleSearch(300);
    });
    searchRetry.addEventListener('click', function () {
      searchInput.focus();
      scheduleSearch(0);
    });
    searchDd.addEventListener('mousedown', function (e) {
      if (e.button === 0 && (e.target.closest('[role="option"]') || e.target === searchRetry)) e.preventDefault();
    });
    searchOptions.addEventListener('click', function (e) {
      if (e.target.closest('[data-search-result]')) trackMobileSearch('mobile_search_result_click');
    });
    document.addEventListener('pointerdown', function (e) {
      if (!searchDd.hidden && !searchWrap.contains(e.target) && !searchToggle.contains(e.target)) {
        closeSearch(false);
      }
    });
    function closeOnSearchFocusOut() {
      setTimeout(function () {
        var focused = document.activeElement;
        if (!searchWrap.contains(focused) && focused !== searchToggle) closeSearch(false);
      }, 0);
    }
    function dismissSearchOnEscape(e) {
      if (e.key === 'Escape' && !searchDd.hidden) {
        e.preventDefault();
        if (!searchBreakpoint.matches) searchInput.focus();
        closeSearch(searchBreakpoint.matches);
      }
    }
    searchWrap.addEventListener('focusout', closeOnSearchFocusOut);
    searchToggle.addEventListener('focusout', closeOnSearchFocusOut);
    searchWrap.addEventListener('keydown', dismissSearchOnEscape);
    searchToggle.addEventListener('keydown', dismissSearchOnEscape);
    searchInput.addEventListener('keydown', function (e) {
      if (e.isComposing) return;
      var options = searchOptions.children;
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        openSearchSuggestions();
        if (!options.length) return;
        e.preventDefault();
        var index = activeIndex + (e.key === 'ArrowDown' ? 1 : -1);
        if (index >= options.length) index = 0;
        if (index < 0) index = options.length - 1;
        setActive(index);
      } else if (e.key === 'Enter' && !searchDd.hidden && options.length) {
        e.preventDefault();
        options[Math.max(0, activeIndex)].click();
      } else if (e.key === 'Enter' && !searchDd.hidden && !searchRetry.hidden) {
        e.preventDefault();
        searchRetry.click();
      }
    });
  }

  /* ---- Фильтр-тоггл (мобильный, каталог) ---- */
  var filterToggle = document.getElementById('rdFilterToggle');
  var filtersPanel = document.getElementById('rdFiltersPanel');
  /* ---- Аккордеон разделов фильтра ---- */
  if (filtersPanel) {
    filtersPanel.addEventListener('click', function (e) {
      var head = e.target.closest('.rd-facet-head');
      if (!head) return;
      var facet = head.closest('.rd-facet');
      if (!facet) return;
      var isOpen = facet.classList.toggle('is-open');
      head.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    });
  }
  if (filterToggle && filtersPanel) {
    filterToggle.addEventListener('click', function () {
      var isOpen = filtersPanel.classList.toggle('open');
      filterToggle.setAttribute('aria-expanded', String(isOpen));
    });
  }

})();
