/* A search is temporary. Only an explicit choice changes the tab's page. */
(function () {
  'use strict';
  let serial = 0;

  window.gpPagePicker = function (root, pages, selectedId, onSelect) {
    const id = 'gp-pages-' + (++serial);
    root.classList.add('gp-page-picker');
    root.innerHTML = `
      <input type="text" data-page-search role="combobox" aria-label="Unraid page"
        aria-autocomplete="list" aria-controls="${id}" aria-expanded="false"
        autocomplete="off" spellcheck="false" placeholder="Search by name, menu or path">
      <div class="gp-page-popup" hidden>
        <div role="listbox" aria-label="Available Unraid pages" id="${id}"></div>
        <div role="status"></div>
      </div>`;
    const input = root.querySelector('input');
    const popup = root.querySelector('.gp-page-popup');
    const list = popup.firstElementChild;
    const status = popup.lastElementChild;
    let matches, active, editing;

    function close() {
      editing = false;
      popup.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
      const page = pages.find(p => p.id === selectedId);
      input.value = page ? [page.title, page.menu, page.path].filter(Boolean).join(' · ')
        : selectedId ? 'Unavailable here: ' + selectedId : '';
      input.setSelectionRange(0, 0);
    }

    function highlight(index) {
      list.children[active]?.setAttribute('aria-selected', 'false');
      active = index;
      const row = list.children[index];
      if (!row) {
        input.removeAttribute('aria-activedescendant');
        return;
      }
      row.setAttribute('aria-selected', 'true');
      input.setAttribute('aria-activedescendant', row.id);
      row.scrollIntoView({block: 'nearest'});
    }

    function show(query) {
      const terms = query.trim().toLowerCase().split(/\s+/);
      matches = pages.filter(page => {
        const text = [page.title, page.menu, page.path].join(' ').toLowerCase();
        return terms.every(term => text.includes(term));
      });
      active = -1;
      list.replaceChildren(...matches.map((page, i) => {
        const row = document.createElement('div');
        row.id = id + '-' + i;
        row.setAttribute('role', 'option');
        row.setAttribute('aria-selected', 'false');
        const title = document.createElement('strong');
        title.textContent = page.title;
        const detail = document.createElement('span');
        detail.textContent = [page.menu, page.path].filter(Boolean).join(' · ');
        row.append(title, detail);
        return row;
      }));
      status.textContent = matches.length ? '' : pages.length ? 'No matching pages' : 'No pages available';
      const rect = input.getBoundingClientRect();
      const below = window.innerHeight - rect.bottom;
      const above = below < 240 && rect.top > below;
      popup.classList.toggle('gp-page-above', above);
      popup.style.maxHeight = Math.min(320, Math.max(100, (above ? rect.top : below) - 12)) + 'px';
      popup.hidden = false;
      popup.scrollTop = 0;
      input.setAttribute('aria-expanded', 'true');
      highlight(query.trim() ? 0 : matches.findIndex(p => p.id === selectedId));
    }

    function open() {
      if (!popup.hidden || input.disabled) return;
      input.select();
      show('');
    }

    function choose(index) {
      if (input.disabled || popup.hidden || !matches[index]) return;
      selectedId = matches[index].id;
      close();
      input.select();
      onSelect(selectedId);
    }

    input.addEventListener('focus', open);
    input.addEventListener('click', () => {
      open();
      if (!editing) input.select();
    });
    input.addEventListener('blur', close);
    input.addEventListener('input', () => {
      editing = true;
      show(input.value);
    });
    input.addEventListener('keydown', event => {
      if (event.isComposing) return;
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        open();
        const last = matches.length - 1;
        if (last < 0) return;
        highlight(event.key === 'ArrowDown' ? Math.min(last, active + 1) : active < 0 ? last : Math.max(0, active - 1));
      } else if (!popup.hidden && event.key === 'Enter') {
        event.preventDefault();
        choose(active);
      } else if (!popup.hidden && event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        close();
        input.select();
      }
    });
    // Keep focus on the input through the click; touch scrolling stays native.
    popup.addEventListener('mousedown', event => event.preventDefault());
    list.addEventListener('click', event => {
      const row = event.target.closest('[role=option]');
      if (row) choose(Array.prototype.indexOf.call(list.children, row));
    });
    close();
  };
})();
