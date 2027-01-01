// Collection page progressive enhancements: filter the Add games list,
// copy plain-text/acquisition lists, remember folded sections, and preserve
// scroll position across inline item removals.

bindAddFilter();
bindOccasionFilter();
bindSortableTables();
bindCopy();
rememberFolds();
keepScroll();

function bindAddFilter() {
  document.querySelectorAll('.collection-add-form').forEach((form) => {
    const filter = form.querySelector('.collection-add-filter');
    const gamesOnly = form.querySelector('.collection-add-games-only');
    const list = form.querySelector('.collection-add-list');
    const empty = form.querySelector('.collection-add-empty');
    const submit = form.querySelector('.collection-add-submit');
    if (!filter || !list) {
      return;
    }
    const choices = [...list.querySelectorAll('.collection-choice')];

    function updateSubmit() {
      const selected = list.querySelectorAll('input:checked').length;
      submit.disabled = selected === 0;
      submit.textContent = selected === 0
        ? 'Add selected games'
        : `Add ${selected} ${selected === 1 ? 'game' : 'games'}`;
    }

    function applyFilter() {
      const needle = filter.value.trim().toLowerCase();
      let shown = 0;
      choices.forEach((choice) => {
        const match = choice.querySelector('input').checked
          || ((needle === '' || choice.dataset.title.includes(needle))
            && (!gamesOnly || !gamesOnly.checked || choice.dataset.game === '1'));
        choice.hidden = !match;
        shown += match ? 1 : 0;
      });
      if (empty) {
        empty.hidden = shown > 0;
      }
    }

    filter.addEventListener('input', applyFilter);
    if (gamesOnly) {
      gamesOnly.addEventListener('change', applyFilter);
    }
    applyFilter();
    filter.addEventListener('keydown', (event) => {
      if (event.key === 'Enter') {
        event.preventDefault();
      }
    });
    list.addEventListener('change', updateSubmit);
    updateSubmit();
  });
}

function bindOccasionFilter() {
  document.querySelectorAll('.collection-occasion-form').forEach((form) => {
    const filter = form.querySelector('.collection-occasion-filter');
    const gamesOnly = form.querySelector('.collection-occasion-games-only');
    const unkeptOnly = form.querySelector('.collection-occasion-unkept-only');
    const select = form.querySelector('select[name="item_id"]');
    if (!filter || !select) {
      return;
    }
    const allOptions = [...select.options].map((opt) => ({
      value: opt.value,
      text: opt.textContent,
      title: opt.dataset.title || '',
      isGame: opt.dataset.game === '1',
      isKept: opt.dataset.kept === '1',
    }));

    function applyFilter() {
      const needle = filter.value.trim().toLowerCase();
      const prev = select.value;
      const matches = allOptions.filter((opt) =>
        (needle === '' || opt.title.includes(needle))
        && (!gamesOnly || !gamesOnly.checked || opt.isGame)
        && (!unkeptOnly || !unkeptOnly.checked || !opt.isKept)
      );
      select.textContent = '';
      if (matches.length === 0) {
        const empty = document.createElement('option');
        empty.value = '';
        empty.textContent = 'No matching items';
        empty.disabled = true;
        empty.selected = true;
        select.appendChild(empty);
        return;
      }
      let keepPrev = false;
      matches.forEach((opt) => {
        const el = document.createElement('option');
        el.value = opt.value;
        el.textContent = opt.text;
        if (opt.value === prev) {
          el.selected = true;
          keepPrev = true;
        }
        select.appendChild(el);
      });
      if (!keepPrev) {
        select.options[0].selected = true;
      }
    }

    filter.addEventListener('input', applyFilter);
    filter.addEventListener('keydown', (event) => {
      if (event.key === 'Enter') {
        event.preventDefault();
      }
    });
    if (gamesOnly) {
      gamesOnly.addEventListener('change', applyFilter);
    }
    if (unkeptOnly) {
      unkeptOnly.addEventListener('change', applyFilter);
    }
    applyFilter();
  });
}

function bindSortableTables() {
  const tables = document.querySelectorAll('table.collection-items-table');
  if (tables.length === 0) {
    return;
  }
  const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
  const status = document.getElementById('collection-sort-status');
  const hasInvokerCommands = 'commandForElement' in HTMLButtonElement.prototype;

  function sortTable(table, button) {
    const th = button.closest('th');
    if (!th || !table.tBodies[0]) {
      return;
    }
    const direction = th.getAttribute('aria-sort') === 'ascending' ? 'descending' : 'ascending';
    for (const header of table.tHead.rows[0].cells) {
      header.removeAttribute('aria-sort');
    }
    th.setAttribute('aria-sort', direction);

    const tbody = table.tBodies[0];
    const index = th.cellIndex;
    const type = th.dataset.type || 'text';
    const factor = direction === 'ascending' ? 1 : -1;

    // Read each row's sort key once before sorting.
    const keyed = [...tbody.rows].map((row) => {
      const cell = row.cells[index];
      const raw = cell.dataset.value ?? cell.textContent.trim();
      return { row, key: type === 'number' ? Number(raw) : raw };
    });

    keyed.sort((a, b) => {
      if (type === 'number') {
        return factor * (a.key - b.key);
      }
      return factor * collator.compare(a.key, b.key);
    });

    for (const entry of keyed) {
      if (typeof tbody.moveBefore === 'function') {
        tbody.moveBefore(entry.row, null);
      } else {
        tbody.appendChild(entry.row);
      }
    }

    if (status) {
      status.textContent = `Sorted by ${button.textContent.trim()}, ${direction}, ${keyed.length} rows`;
    }
  }

  tables.forEach((table) => {
    table.addEventListener('command', (event) => {
      if (event.command === '--sort' && event.source) {
        sortTable(table, event.source);
      }
    });
    if (!hasInvokerCommands && table.tHead) {
      for (const button of table.tHead.querySelectorAll('button[command="--sort"]')) {
        button.addEventListener('click', () => sortTable(table, button));
      }
    }
  });
}

function bindCopy() {
  document.querySelectorAll('.collection-copy').forEach((button) => {
    button.addEventListener('click', async () => {
      const target = document.getElementById(button.dataset.copy);
      const status = button.nextElementSibling;
      if (!target) {
        return;
      }
      try {
        await navigator.clipboard.writeText(target.value);
        if (status) {
          status.textContent = 'Copied.';
        }
      } catch (e) {
        target.select();
        if (status) {
          status.textContent = 'Press Ctrl/Cmd+C to copy.';
        }
      }
    });
  });
}

function rememberFolds() {
  const page = document.querySelector('.collection-page');
  if (!page) {
    return;
  }
  const key = `keeplore-collection-folds-${page.dataset.collectionKey || 'kept'}`;
  let saved = {};
  try {
    saved = JSON.parse(window.sessionStorage.getItem(key) || '{}') || {};
  } catch (e) {
    saved = {};
  }
  document.querySelectorAll('details[data-fold]').forEach((el) => {
    const id = el.dataset.fold;
    if (Object.prototype.hasOwnProperty.call(saved, id) && !el.hasAttribute('data-fold-keep-open')) {
      el.open = Boolean(saved[id]);
    }
    el.addEventListener('toggle', () => {
      saved[id] = el.open;
      try {
        window.sessionStorage.setItem(key, JSON.stringify(saved));
      } catch (e) {
        // Ignore storage errors.
      }
    });
  });
}

function keepScroll() {
  const key = 'keeplore-collection-scroll';
  try {
    const y = window.sessionStorage.getItem(key);
    if (y !== null) {
      window.sessionStorage.removeItem(key);
      window.scrollTo(0, Number(y) || 0);
    }
  } catch (e) {
    // Ignore storage errors.
  }
  document.querySelectorAll('.collection-keep-scroll').forEach((form) => {
    form.addEventListener('submit', () => {
      try {
        window.sessionStorage.setItem(key, String(window.scrollY));
      } catch (e) {
        // Ignore storage errors.
      }
    });
  });
}
