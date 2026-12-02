// Админ-панель: статистика, пользователи, врачи, отделения

let me = null;              // текущий администратор — себя заблокировать или удалить нельзя
let lastStats = null;       // данные статистики — чтобы перерисовать графики при смене темы без запроса
let departments = [];       // для выпадающих списков
let editingDoctorId = null; // id врача в форме редактирования (null — форма добавления)
const charts = {};          // созданные графики Chart.js: перед повторным рисованием старый удаляем
const loaded = new Set();   // вкладки, которые уже загружены

const WEEKDAYS = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];

// ---------- Графики ----------
// Цвета берём из CSS-переменных текущей темы, чтобы графики совпадали со светлой/тёмной темой
const cssVar = (name) => getComputedStyle(document.documentElement).getPropertyValue(name).trim();

function drawChart(key, canvas, config) {
  charts[key]?.destroy(); // Chart.js не умеет рисовать поверх существующего графика
  Chart.defaults.color = cssVar('--muted');
  Chart.defaults.borderColor = cssVar('--chart-grid');
  charts[key] = new Chart(canvas, config);
}

// «Ахметов Арман» → «Ахметов А.» — короткая подпись под столбцом
const shortName = (fullName) => {
  const [surname, name] = fullName.split(' ');
  return name ? `${surname} ${name[0]}.` : surname;
};

const barOptions = (extra = {}) => ({
  responsive: true,
  maintainAspectRatio: false,
  animation: false,
  plugins: { legend: { labels: { boxWidth: 12 } } },
  ...extra,
});

function kpi(label, value, sub) {
  return h('div', { class: 'card kpi' },
    h('div', { class: 'label' }, label),
    h('div', { class: 'value' }, value),
    sub ? h('div', { class: 'small muted' }, sub) : null);
}

// ---------- Статистика ----------
async function loadStats() {
  lastStats = await api.get(`/api/stats/overview?days=${$('stats-days').value}`);
  renderStats(lastStats);
}

function renderStats({ days, summary, doctor_load: load, top_diagnoses: top, departments: deps }) {
  render('kpis',
    kpi(`Приёмов за ${days} дн.`, summary.visits, `отменено ${summary.cancel_percent}% записей`),
    kpi('Предстоящих записей', summary.upcoming),
    kpi('Пациентов', summary.patients),
    kpi('Врачей', summary.doctors));

  // Загрузка врачей: столбцы «состоялось», «отменено» и «запланировано» друг на друге
  drawChart('load', $('load-chart'), {
    type: 'bar',
    data: {
      labels: load.map((d) => shortName(d.full_name)),
      datasets: [
        { label: 'Состоялось', data: load.map((d) => d.done), backgroundColor: cssVar('--chart-1') },
        { label: 'Запланировано', data: load.map((d) => d.booked), backgroundColor: cssVar('--chart-2') },
        { label: 'Отменено', data: load.map((d) => d.cancelled), backgroundColor: cssVar('--chart-3') },
      ],
    },
    options: barOptions({
      scales: { x: { stacked: true }, y: { stacked: true, ticks: { precision: 0 } } },
      plugins: {
        legend: { labels: { boxWidth: 12 } },
        tooltip: { callbacks: { title: (items) => `${load[items[0].dataIndex].full_name} (${load[items[0].dataIndex].specialty})` } },
      },
    }),
  });

  // Топ диагнозов: горизонтальные столбцы
  drawChart('diagnoses', $('diagnoses-chart'), {
    type: 'bar',
    data: {
      labels: top.map((d) => d.icd_code),
      datasets: [{ label: 'Случаев', data: top.map((d) => d.cases), backgroundColor: cssVar('--chart-1') }],
    },
    options: barOptions({
      indexAxis: 'y',
      plugins: {
        legend: { display: false },
        tooltip: { callbacks: { title: (items) => `${top[items[0].dataIndex].icd_code} — ${top[items[0].dataIndex].title}` } },
      },
      scales: { x: { ticks: { precision: 0 } } },
    }),
  });

  render('departments-stats', deps.length
    ? h('table', {},
      h('thead', {}, h('tr', {}, ['Отделение', 'Врачей', 'Записей', 'Состоялось', 'Отменено', 'Пациентов'].map((t) => h('th', {}, t)))),
      h('tbody', {}, deps.map((d) => h('tr', {},
        h('td', {}, d.name), h('td', {}, d.doctors), h('td', {}, d.appointments),
        h('td', {}, d.done), h('td', {}, d.cancelled), h('td', {}, d.patients)))))
    : empty('Отделений нет'));
}

// ---------- Пользователи ----------
let usersRequest = 0; // номер последнего запроса списка

async function loadUsers() {
  // Если человек быстро печатает, ответы могут прийти не по порядку. Номер запроса
  // позволяет показать только ответ на самый последний и не затереть его старым.
  const requestId = ++usersRequest;
  const params = new URLSearchParams();
  // URLSearchParams сам кодирует значения для адреса (кириллица, пробелы, &)
  if ($('user-search').value.trim()) params.set('q', $('user-search').value.trim());
  if ($('role-filter').value) params.set('role', $('role-filter').value);
  if ($('status-filter').value) params.set('status', $('status-filter').value);
  const { users } = await api.get(`/api/users?${params}`);
  if (requestId !== usersRequest) return;

  render('users', users.length
    ? h('table', {},
      h('thead', {}, h('tr', {}, h('th', {}, 'Логин'), h('th', {}, 'Роль'), h('th', {}, 'ФИО'), h('th', {}, 'Статус'), h('th', {}))),
      h('tbody', {}, users.map((u) => h('tr', {},
        h('td', {}, h('strong', {}, u.login), h('div', { class: 'small muted' }, `с ${fmt.date(u.created_at)}`)),
        h('td', {}, h('span', { class: `badge ${u.role === 'admin' ? 'badge-critical' : u.role === 'doctor' ? 'badge-info' : ''}` }, LABELS.role[u.role])),
        h('td', {}, u.full_name ?? '—'),
        h('td', {}, u.is_blocked
          ? h('span', { class: 'badge badge-critical' }, 'заблокирован')
          : h('span', { class: 'badge badge-ok' }, 'активен')),
        h('td', {}, u.id === me.id
          ? h('span', { class: 'small muted' }, 'это вы')
          : h('div', { class: 'row', style: 'flex-wrap:nowrap' },
            h('button', { class: 'btn btn-outline btn-sm', onclick: action(() => toggleBlock(u)) }, u.is_blocked ? 'Разблокировать' : 'Заблокировать'),
            h('button', { class: 'btn btn-danger btn-sm', onclick: action(() => removeUser(u)) }, 'Удалить')))))))
    : empty('Никого не найдено'));
}

async function toggleBlock(user) {
  const blocked = !user.is_blocked;
  if (blocked && !confirm(`Заблокировать ${user.login}? Пользователь не сможет войти, открытая сессия сразу отключится.`)) return;
  await api.patch(`/api/users/${user.id}/block`, { blocked });
  toast(blocked ? `${user.login} заблокирован` : `${user.login} разблокирован`);
  await loadUsers();
}

async function removeUser(user) {
  if (!confirm(`Удалить учётную запись ${user.login}? Это нельзя отменить.\n\nЕсли у пользователя есть записи или медкарта, удаление будет отклонено — тогда его можно заблокировать.`)) return;
  await api.delete(`/api/users/${user.id}`);
  toast(`Учётная запись ${user.login} удалена`);
  await loadUsers();
}

// ---------- Отделения (общий список для форм) ----------
async function loadDepartmentList() {
  ({ departments } = await api.get('/api/departments'));
  render('d-department_id',
    h('option', { value: '' }, '— без отделения —'),
    departments.map((d) => h('option', { value: d.id }, d.name)));
}

// ---------- Врачи ----------
async function loadDoctors() {
  const { doctors } = await api.get('/api/doctors');
  render('doctors', doctors.length
    ? h('table', {},
      h('thead', {}, h('tr', {}, ['ФИО', 'Специальность', 'Отделение', 'Каб.', 'Логин', ''].map((t) => h('th', {}, t)))),
      h('tbody', {}, doctors.map((d) => h('tr', {},
        h('td', {}, d.full_name, d.is_blocked ? h('div', {}, h('span', { class: 'badge badge-critical' }, 'заблокирован')) : null),
        h('td', {}, d.specialty),
        h('td', {}, d.department_name ?? '—'),
        h('td', {}, d.cabinet ?? '—'),
        h('td', {}, d.login),
        h('td', {}, h('div', { class: 'row', style: 'flex-wrap:nowrap' },
          h('button', { class: 'btn btn-outline btn-sm', onclick: action(() => editDoctor(d.id)) }, 'Изменить'),
          h('button', { class: 'btn btn-danger btn-sm', onclick: action(() => removeDoctor(d)) }, 'Удалить')))))))
    : empty('Врачей нет'));
}

// Строки расписания: день недели (галочка) + время начала и конца
function renderSchedule(schedule = []) {
  const byDay = Object.fromEntries(schedule.map((s) => [s.weekday, s]));
  render('schedule', WEEKDAYS.map((name, i) => {
    const day = i + 1;
    const item = byDay[day];
    return h('div', { class: 'dyn-row', style: 'grid-template-columns:56px 1fr 1fr', 'data-weekday': day },
      h('label', { class: 'row', style: 'margin:0;gap:6px;color:var(--text)' },
        h('input', { type: 'checkbox', name: 'works', checked: Boolean(item) }), name),
      h('input', { type: 'time', name: 'time_from', value: item?.time_from ?? '09:00', 'aria-label': `${name}: начало` }),
      h('input', { type: 'time', name: 'time_to', value: item?.time_to ?? (day === 6 ? '13:00' : '17:00'), 'aria-label': `${name}: конец` }));
  }));
}

function collectSchedule(slotMinutes) {
  return [...$('schedule').children]
    .filter((row) => row.querySelector('[name=works]').checked)
    .map((row) => ({
      weekday: Number(row.dataset.weekday),
      time_from: row.querySelector('[name=time_from]').value,
      time_to: row.querySelector('[name=time_to]').value,
      slot_minutes: slotMinutes,
    }));
}

function resetDoctorForm() {
  editingDoctorId = null;
  const form = $('doctor-form');
  form.reset();
  showFieldErrors(form);
  render('doctor-form-title', 'Добавить врача');
  $('doctor-submit').textContent = 'Создать';
  $('doctor-cancel').classList.add('hidden');
  // Логин и пароль задаются только при создании врача
  $('doctor-credentials').classList.remove('hidden');
  form.login.required = true;
  form.password.required = true;
  renderSchedule([1, 2, 3, 4, 5].map((weekday) => ({ weekday, time_from: '09:00', time_to: '17:00' })));
}

async function editDoctor(id) {
  const { doctor } = await api.get(`/api/doctors/${id}`);
  editingDoctorId = id;
  const form = $('doctor-form');
  showFieldErrors(form);
  form.full_name.value = doctor.full_name;
  form.specialty.value = doctor.specialty;
  form.department_id.value = doctor.department_id ?? '';
  form.cabinet.value = doctor.cabinet ?? '';
  form.slot_minutes.value = doctor.schedule[0]?.slot_minutes ?? 30;
  $('doctor-credentials').classList.add('hidden');
  form.login.required = false;
  form.password.required = false;
  renderSchedule(doctor.schedule);
  render('doctor-form-title', `Изменить: ${doctor.full_name}`);
  $('doctor-submit').textContent = 'Сохранить';
  $('doctor-cancel').classList.remove('hidden');
  form.scrollIntoView({ block: 'start' });
}

async function saveDoctor(data) {
  const body = {
    full_name: data.full_name,
    specialty: data.specialty,
    department_id: data.department_id ? Number(data.department_id) : null,
    cabinet: data.cabinet,
    schedule: collectSchedule(Number(data.slot_minutes)),
  };
  if (editingDoctorId) {
    await api.patch(`/api/doctors/${editingDoctorId}`, body);
    toast('Данные врача сохранены');
  } else {
    await api.post('/api/doctors', { ...body, login: data.login.toLowerCase(), password: data.password });
    toast(`Врач добавлен, логин: ${data.login.toLowerCase()}`);
  }
  resetDoctorForm();
  await Promise.all([loadDoctors(), loadDepartments()]);
  loaded.delete('users-tab'); // список пользователей изменился — перезагрузить при открытии вкладки
}

async function removeDoctor(doctor) {
  if (!confirm(`Удалить врача ${doctor.full_name} вместе с учётной записью ${doctor.login}?\n\nЕсли у врача есть приёмы или визиты, удаление будет отклонено — тогда его можно заблокировать на вкладке «Пользователи».`)) return;
  await api.delete(`/api/doctors/${doctor.id}`);
  toast(`Врач ${doctor.full_name} удалён`);
  if (editingDoctorId === doctor.id) resetDoctorForm();
  await Promise.all([loadDoctors(), loadDepartments()]);
  loaded.delete('users-tab');
}

// ---------- Отделения ----------
async function loadDepartments() {
  await loadDepartmentList();
  const { doctors } = await api.get('/api/doctors');
  render('departments', departments.length
    ? h('table', {},
      h('thead', {}, h('tr', {}, ['Название', 'Заведующий', 'Врачей', ''].map((t) => h('th', {}, t)))),
      h('tbody', {}, departments.map((dep) => departmentRow(dep, doctors.filter((d) => d.department_id === dep.id)))))
    : empty('Отделений нет'));
}

// Строка отделения: поля можно менять прямо в таблице, затем «Сохранить»
function departmentRow(dep, depDoctors) {
  const name = h('input', { value: dep.name, maxlength: 100, required: true, 'aria-label': 'Название отделения' });
  const head = h('select', { 'aria-label': 'Заведующий' },
    h('option', { value: '' }, '— не назначен —'),
    depDoctors.map((d) => h('option', { value: d.id, selected: d.id === dep.head_doctor_id }, d.full_name)));
  return h('tr', {},
    h('td', {}, name),
    h('td', {}, head),
    h('td', {}, dep.doctors_count),
    h('td', {}, h('div', { class: 'row', style: 'flex-wrap:nowrap' },
      h('button', {
        class: 'btn btn-outline btn-sm',
        onclick: action(async () => {
          await api.patch(`/api/departments/${dep.id}`, { name: name.value, head_doctor_id: head.value ? Number(head.value) : null });
          toast('Отделение сохранено');
          await Promise.all([loadDepartments(), loadDoctors()]);
        }),
      }, 'Сохранить'),
      h('button', {
        class: 'btn btn-danger btn-sm',
        onclick: action(async () => {
          if (!confirm(`Удалить отделение «${dep.name}»? Врачи останутся, но без отделения.`)) return;
          await api.delete(`/api/departments/${dep.id}`);
          toast('Отделение удалено');
          await Promise.all([loadDepartments(), loadDoctors()]);
        }),
      }, 'Удалить'))));
}

// ---------- Запуск ----------
const LOADERS = {
  'stats-tab': loadStats,
  'users-tab': loadUsers,
  'doctors-tab': () => Promise.all([loadDepartmentList(), loadDoctors()]),
  'departments-tab': loadDepartments,
};

function openTab(tabId) {
  if (loaded.has(tabId)) return;
  loaded.add(tabId);
  action(LOADERS[tabId])();
}

(async () => {
  me = await initPage('admin');
  initTabs(openTab);
  // Сменили тему — перекрашиваем графики (данные уже есть, запрос не нужен)
  uiSettings.onChange(() => { if (lastStats) renderStats(lastStats); });

  $('stats-days').addEventListener('change', action(loadStats));
  // Поиск — когда пользователь перестал печатать на 300 мс, а не на каждую букву
  $('user-search').addEventListener('input', debounce(action(loadUsers), 300));
  $('role-filter').addEventListener('change', action(loadUsers));
  $('status-filter').addEventListener('change', action(loadUsers));

  submitForm($('doctor-form'), saveDoctor);
  $('doctor-cancel').addEventListener('click', resetDoctorForm);
  submitForm($('department-form'), async (data) => {
    await api.post('/api/departments', { name: data.name });
    $('department-form').reset();
    toast('Отделение создано');
    await loadDepartments();
  });

  resetDoctorForm();
  openTab('stats-tab');
})().catch(() => { /* перенаправление на вход или свою страницу */ });
