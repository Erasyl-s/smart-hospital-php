// Общие функции для всех страниц: запросы к API (с CSRF-токеном), создание элементов,
// форматирование, проверка входа и шапка страницы.
//
// Безопасность (XSS): данные из БД (имена, жалобы и т.д.) никогда не вставляются через innerHTML.
// Функция h() создаёт элементы через document.createElement и добавляет текст как текст,
// поэтому строка вида «<script>…</script>» в имени пациента отобразится буквами, а не выполнится.

const HOSPITAL_TZ = 'Asia/Almaty';
const HOME = { patient: '/patient.html', doctor: '/doctor.html', admin: '/admin.html' };
const LOGIN_PAGE = '/login.html';

// ---------- Запросы к API ----------
// Cookie сессии браузер отправляет сам (тот же сайт). Для изменяющих запросов (POST, PATCH, DELETE)
// добавляем заголовок X-CSRF-Token — без него сервер ответит 403.

let csrfToken = null;

// Токен приходит в ответах /api/auth/me, login, register. Если его ещё нет — спрашиваем отдельно.
async function getCsrfToken() {
  if (!csrfToken) {
    const res = await fetch('/api/auth/csrf', { credentials: 'same-origin' });
    csrfToken = (await res.json()).csrf_token;
  }
  return csrfToken;
}

async function apiRequest(method, url, body, retried = false) {
  const headers = {};
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  if (method !== 'GET') headers['X-CSRF-Token'] = await getCsrfToken();

  const res = await fetch(url, {
    method,
    headers,
    credentials: 'same-origin',
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  let data = null;
  try {
    data = await res.json();
  } catch {
    // ответ без JSON (например, страница ошибки хостинга)
  }
  if (data?.csrf_token) csrfToken = data.csrf_token;

  const onLoginPage = location.pathname === LOGIN_PAGE;
  // Токен устарел (например, сессия истекла) — берём новый и повторяем запрос один раз
  if (res.status === 403 && data?.code === 'csrf' && !retried) {
    csrfToken = null;
    return apiRequest(method, url, body, true);
  }
  // Сессия истекла — на страницу входа (кроме самой страницы входа, иначе бесконечная перезагрузка)
  if (res.status === 401 && !onLoginPage) {
    location.href = LOGIN_PAGE;
    throw new Error('Требуется вход');
  }
  // Админ заблокировал учётку, пока страница была открыта — на вход с объяснением
  if (res.status === 403 && data?.code === 'blocked' && !onLoginPage) {
    location.href = `${LOGIN_PAGE}?blocked=1`;
    throw new Error(data.error);
  }
  if (!res.ok) {
    const err = new Error(data?.error || `Ошибка ${res.status}`);
    err.status = res.status;
    err.details = data?.details || {}; // ошибки по полям: { iin: 'ИИН должен состоять из 12 цифр' }
    throw err;
  }
  return data;
}

const api = {
  get: (url) => apiRequest('GET', url),
  post: (url, body = {}) => apiRequest('POST', url, body),
  patch: (url, body = {}) => apiRequest('PATCH', url, body),
  delete: (url) => apiRequest('DELETE', url),
};

// ---------- Создание элементов ----------
// h('button', { class: 'btn', onclick: fn }, 'Текст') → <button class="btn">Текст</button>
function h(tag, attrs, ...children) {
  const el = document.createElement(tag);
  for (const [key, value] of Object.entries(attrs || {})) {
    if (value === null || value === undefined || value === false) continue;
    if (key === 'class') el.className = value;
    else if (key.startsWith('on')) el.addEventListener(key.slice(2), value);
    else if (key === 'value') el.value = value;
    else el.setAttribute(key, value === true ? '' : value);
  }
  for (const child of children.flat(Infinity)) {
    if (child === null || child === undefined || child === false) continue;
    el.append(child instanceof Node ? child : String(child)); // строка добавляется как текст
  }
  return el;
}

// Заменить содержимое элемента
function render(target, ...children) {
  const el = typeof target === 'string' ? document.getElementById(target) : target;
  el.replaceChildren(...children.flat(Infinity).filter((c) => c !== null && c !== undefined && c !== false));
  return el;
}

const $ = (id) => document.getElementById(id);
const empty = (text) => h('div', { class: 'empty' }, text);
const capitalize = (s) => s.charAt(0).toUpperCase() + s.slice(1);

// «Схлопывает» частые вызовы: fn выполнится через ms после последнего вызова.
// Нужно для поиска по мере ввода — запрос уходит, когда человек перестал печатать.
function debounce(fn, ms) {
  let timer = null;
  return (...args) => {
    clearTimeout(timer);
    timer = setTimeout(() => fn(...args), ms);
  };
}

// ---------- Уведомления ----------
function toast(text, type = 'ok') {
  let box = document.querySelector('.toast-box');
  if (!box) {
    box = h('div', { class: 'toast-box' });
    document.body.append(box);
  }
  const el = h('div', { class: `toast ${type}` }, text);
  box.append(el);
  setTimeout(() => el.remove(), 4000);
}

// Обёртка для обработчиков: показывает ошибку уведомлением и блокирует кнопку на время запроса
function action(fn) {
  return async (event) => {
    const button = event?.currentTarget instanceof HTMLButtonElement ? event.currentTarget : null;
    if (button) button.disabled = true;
    try {
      await fn(event);
    } catch (err) {
      toast(err.message, 'error');
    } finally {
      if (button) button.disabled = false;
    }
  };
}

// Показать ошибки сервера по полям формы: подсветить поле и вывести текст под ним.
// Имена полей формы совпадают с именами полей API (full_name, iin, ...).
// Возвращает ошибки, для которых в форме нет поля (например, «schedule.1») — их покажем отдельно.
function showFieldErrors(form, details = {}) {
  form.querySelectorAll('.field-error').forEach((el) => el.remove());
  form.querySelectorAll('[aria-invalid]').forEach((el) => el.removeAttribute('aria-invalid'));
  const unmatched = [];
  for (const [name, message] of Object.entries(details)) {
    const input = form.elements[name];
    if (!input || !input.closest('.field')) {
      unmatched.push(message);
      continue;
    }
    input.setAttribute('aria-invalid', 'true');
    input.closest('.field').append(h('div', { class: 'field-error' }, message));
  }
  return unmatched;
}

// ---------- Форматирование ----------
// Сервер отдаёт дату-время в виде '2026-12-02 10:30:00' (время больницы), без часового пояса
const parseDate = (s) => new Date(String(s).replace(' ', 'T'));
const fmt = {
  date: (d) => parseDate(d).toLocaleDateString('ru-RU'),
  time: (d) => parseDate(d).toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit' }),
  dateTime: (d) => `${fmt.date(d)} ${fmt.time(d)}`,
  weekday: (d) => parseDate(d).toLocaleDateString('ru-RU', { weekday: 'short', day: 'numeric', month: 'long' }),
  age(birthDate) {
    const b = parseDate(birthDate);
    const now = new Date();
    let age = now.getFullYear() - b.getFullYear();
    if (now < new Date(now.getFullYear(), b.getMonth(), b.getDate())) age--;
    return age;
  },
};

// Сегодняшняя дата больницы в формате ГГГГ-ММ-ДД (для <input type="date">)
function todayISO() {
  return new Intl.DateTimeFormat('en-CA', { timeZone: HOSPITAL_TZ }).format(new Date());
}

// ---------- Подписи ----------
const LABELS = {
  role: { patient: 'Пациент', doctor: 'Врач', admin: 'Администратор' },
  status: { booked: 'Запланирован', done: 'Состоялся', cancelled: 'Отменён' },
  statusBadge: { booked: 'badge-info', done: 'badge-ok', cancelled: '' },
};

const statusBadge = (status) => h('span', { class: `badge ${LABELS.statusBadge[status]}` }, LABELS.status[status]);

// ---------- Вход и шапка ----------

// Проверяет, что пользователь вошёл и у него нужная роль. Иначе — на вход или на свою страницу.
// Это только удобство интерфейса: настоящую проверку прав делает сервер на каждом запросе.
async function initPage(role) {
  const { user } = await api.get('/api/auth/me');
  if (user.role !== role) {
    location.href = HOME[user.role];
    throw new Error('Чужая страница');
  }
  renderUserbox(user);
  return user;
}

function renderUserbox(user) {
  const name = user.profile?.full_name || user.login;
  render('userbox',
    displaySettingsButton(),
    h('button', { class: 'btn-link', title: 'Профиль и смена пароля', onclick: () => openProfile(user) },
      h('strong', {}, name)),
    h('span', { class: 'muted' }, `· ${LABELS.role[user.role]}`),
    h('button', { class: 'btn btn-outline btn-sm', onclick: logout }, 'Выйти'));
}

// Визит из медкарты: дата, врач, жалобы, диагнозы, назначения
function recordView(r) {
  return h('div', { class: 'record' },
    h('div', { class: 'row', style: 'justify-content:space-between' },
      h('strong', {}, fmt.date(r.visit_date)),
      h('span', { class: 'muted small' }, `${r.doctor_name}, ${r.specialty}`)),
    r.complaints ? h('p', { class: 'small' }, h('span', { class: 'muted' }, 'Жалобы: '), r.complaints) : null,
    h('div', {}, r.diagnoses.map((d) => h('div', {},
      h('span', { class: 'badge badge-info' }, d.icd_code), ' ', d.title,
      d.is_primary ? h('span', { class: 'muted small' }, ' (основной)') : null))),
    r.prescriptions.length
      ? h('ul', { class: 'small' }, r.prescriptions.map((p) => h('li', {}, `${p.drug} ${p.dose} — ${p.per_day} р/день, ${p.days} дн.`)))
      : null);
}

// ---------- Окно «Профиль»: контакты (пациент) и смена пароля (все) ----------
function field(label, attrs) {
  const id = `pf-${attrs.name}`;
  return h('div', { class: 'field' }, h('label', { for: id }, label), h('input', { id, ...attrs }));
}

// Отправка формы с показом ошибок под полями: ошибки сервера приходят в err.details
function submitForm(form, fn) {
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = form.querySelector('button[type=submit]');
    button.disabled = true;
    showFieldErrors(form);
    try {
      await fn(Object.fromEntries(new FormData(form).entries()));
    } catch (err) {
      const unmatched = showFieldErrors(form, err.details);
      toast(unmatched.length ? `${err.message}: ${unmatched.join('; ')}` : err.message, 'error');
    } finally {
      button.disabled = false;
    }
  });
}

function openProfile(user) {
  const p = user.profile;
  const dialog = h('dialog', { class: 'profile-dialog' });
  const close = () => { dialog.close(); dialog.remove(); };

  // Контакты меняет только пациент; ФИО и ИИН — данные документа, их меняет регистратура
  let contactsForm = null;
  if (user.role === 'patient') {
    contactsForm = h('form', { class: 'stack' },
      h('h3', {}, 'Контакты'),
      field('Телефон', { name: 'phone', type: 'tel', value: p.phone ?? '', maxlength: 20, placeholder: '+7 7__ ___ __ __' }),
      field('Email', { name: 'email', type: 'email', value: p.email ?? '', maxlength: 100 }),
      field('Адрес', { name: 'address', value: p.address ?? '', maxlength: 255 }),
      h('p', { class: 'small muted' }, `ИИН ${p.iin} — это ваш логин, изменить его нельзя.`),
      h('button', { class: 'btn', type: 'submit' }, 'Сохранить'));
    submitForm(contactsForm, async (data) => {
      const { patient } = await api.patch('/api/patients/me', data);
      user.profile = patient;
      toast('Контакты сохранены');
    });
  } else if (user.role === 'doctor') {
    contactsForm = h('p', { class: 'small muted' },
      `${p.specialty}, кабинет ${p.cabinet ?? '—'}${p.department_name ? `, ${p.department_name}` : ''}. Данные и расписание меняет администратор.`);
  }

  const passwordForm = h('form', { class: 'stack' },
    h('h3', {}, 'Смена пароля'),
    field('Текущий пароль', { name: 'current_password', type: 'password', required: true, autocomplete: 'current-password' }),
    field('Новый пароль: от 8 символов, буквы и цифры', { name: 'new_password', type: 'password', required: true, minlength: 8, maxlength: 72, autocomplete: 'new-password' }),
    field('Повторите новый пароль', { name: 'repeat_password', type: 'password', required: true, minlength: 8, maxlength: 72, autocomplete: 'new-password' }),
    h('button', { class: 'btn', type: 'submit' }, 'Сменить пароль'));
  submitForm(passwordForm, async ({ current_password, new_password, repeat_password }) => {
    if (new_password !== repeat_password) {
      const err = new Error('Новые пароли не совпадают');
      err.details = { repeat_password: 'Пароли не совпадают' };
      throw err;
    }
    await api.patch('/api/auth/password', { current_password, new_password });
    passwordForm.reset();
    toast('Пароль изменён');
  });

  dialog.append(
    h('div', { class: 'card-header' },
      h('div', {}, h('h2', { style: 'margin:0' }, 'Профиль'),
        h('div', { class: 'small muted' }, `${LABELS.role[user.role]} · ${user.role === 'patient' ? 'ИИН' : 'логин'} ${user.login}`)),
      h('button', { class: 'btn btn-outline btn-sm', type: 'button', onclick: close }, 'Закрыть')),
    contactsForm,
    contactsForm ? h('hr') : null,
    passwordForm);
  dialog.addEventListener('cancel', close); // клавиша Esc
  document.body.append(dialog);
  dialog.showModal();
}

async function logout() {
  await api.post('/api/auth/logout');
  location.href = LOGIN_PAGE;
}

// Переключение вкладок: кнопки .tab с data-tab="id секции"
function initTabs(onChange) {
  const tabs = document.querySelectorAll('.tab');
  tabs.forEach((tab) => tab.addEventListener('click', () => {
    tabs.forEach((t) => {
      t.classList.toggle('active', t === tab);
      $(t.dataset.tab).classList.toggle('hidden', t !== tab);
    });
    onChange?.(tab.dataset.tab);
  }));
}

// ---------- Настройки отображения: тёмная тема, размер текста, контраст ----------
// Сами настройки хранит и применяет js/theme.js (window.uiSettings), здесь — только окно

function displaySettingsButton() {
  return h('button', {
    class: 'btn btn-outline btn-sm',
    type: 'button',
    title: 'Настройки отображения: тёмная тема, размер текста, версия для слабовидящих',
    'aria-label': 'Настройки отображения',
    onclick: openDisplaySettings,
  }, 'Аа');
}

let switchCounter = 0;
function switchRow(label, hint, checked, onChange) {
  const id = `sw-${++switchCounter}`;
  return h('label', { class: 'switch-row', for: id },
    h('span', {}, label, hint ? h('span', { class: 'small muted', style: 'display:block' }, hint) : null),
    h('input', { id, type: 'checkbox', role: 'switch', class: 'switch', checked, onchange: (e) => onChange(e.target.checked) }));
}

function openDisplaySettings() {
  const dialog = h('dialog', { class: 'profile-dialog', 'aria-label': 'Настройки отображения' });
  const close = () => { dialog.close(); dialog.remove(); };

  function fill() {
    const s = uiSettings.get();
    const scaleValue = h('strong', {}, `${s.scale}%`);
    render(dialog,
      h('div', { class: 'card-header' },
        h('h2', { style: 'margin:0' }, 'Отображение'),
        h('button', { class: 'btn btn-outline btn-sm', type: 'button', onclick: close }, 'Закрыть')),

      switchRow('Тёмная тема', s.theme === 'system' ? 'Сейчас — как в системе' : null,
        s.resolvedTheme === 'dark', (on) => { uiSettings.set({ theme: on ? 'dark' : 'light' }); fill(); }),

      h('div', { style: 'padding:10px 0' },
        h('label', { for: 'scale-range', style: 'color:var(--text);font-size:0.9375rem' }, 'Размер текста: ', scaleValue),
        h('input', {
          id: 'scale-range', type: 'range', min: 100, max: 150, step: 10, value: s.scale,
          oninput: (e) => {
            uiSettings.set({ scale: Number(e.target.value) });
            scaleValue.textContent = `${e.target.value}%`;
          },
        }),
        h('div', { class: 'range-scale' }, h('span', {}, 'А'), h('span', { style: 'font-size:1.25rem' }, 'А'))),

      switchRow('Высокий контраст', 'Версия для слабовидящих: чёрный и белый, толстые рамки, подчёркнутые ссылки',
        s.contrast, (on) => { uiSettings.set({ contrast: on }); fill(); }),

      h('hr'),
      h('div', { class: 'row', style: 'justify-content:space-between' },
        h('span', { class: 'small muted' }, 'Настройки сохраняются в этом браузере'),
        h('button', { class: 'btn btn-outline btn-sm', type: 'button', onclick: () => { uiSettings.reset(); fill(); } }, 'Сбросить')));
  }

  fill();
  dialog.addEventListener('cancel', close); // Esc
  document.body.append(dialog);
  dialog.showModal();
}
