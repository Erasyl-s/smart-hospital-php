// Кабинет врача: записи на сегодня, мои пациенты, карточка пациента, запись о визите

let currentPatient = null;    // открытая карточка
let visitAppointment = null;  // приём, к которому относится форма визита (или null)

// ---------- Записи за день (фильтр по дате и статусу) ----------
async function loadToday() {
  const date = $('appt-date').value || todayISO();
  const params = new URLSearchParams({ date });
  if ($('appt-status').value) params.set('status', $('appt-status').value);
  const { appointments } = await api.get(`/api/appointments/doctor?${params}`);
  render('appointments-title', date === todayISO() ? 'Записи на сегодня' : `Записи на ${fmt.date(date)}`);
  render('today', appointments.length
    ? h('table', {},
      h('thead', {}, h('tr', {}, h('th', {}, 'Время'), h('th', {}, 'Пациент'), h('th', {}, 'Статус'), h('th', {}))),
      h('tbody', {}, appointments.map((a) => h('tr', {},
        h('td', {}, h('strong', {}, fmt.time(a.starts_at))),
        h('td', {},
          h('button', { class: 'btn-link', onclick: action(() => openPatient(a.patient_id)) }, a.patient_name),
          h('div', { class: 'small muted' }, `${fmt.age(a.birth_date)} лет${a.reason ? ` · ${a.reason}` : ''}`)),
        h('td', {}, statusBadge(a.status)),
        h('td', {}, a.status === 'booked'
          ? h('button', { class: 'btn btn-sm', onclick: action(() => startVisit(a)) }, 'Провести приём')
          : null)))))
    : empty('Записей нет'));
}

// ---------- Мои пациенты ----------
let patientsRequest = 0; // номер последнего запроса: показываем ответ только на него (см. admin.js)

async function loadPatients() {
  const requestId = ++patientsRequest;
  const q = $('patient-search').value.trim();
  const { patients } = await api.get(`/api/patients/my${q ? `?q=${encodeURIComponent(q)}` : ''}`);
  if (requestId !== patientsRequest) return;
  render('patients', patients.length
    ? h('table', {},
      h('thead', {}, h('tr', {}, h('th', {}, 'ФИО'), h('th', {}, 'Возраст'), h('th', {}, 'Визитов'), h('th', {}, 'Последний визит'))),
      h('tbody', {}, patients.map((p) => h('tr', { class: 'clickable', onclick: action(() => openPatient(p.id)) },
        h('td', {}, p.full_name, h('div', { class: 'small muted' }, `ИИН ${p.iin}`)),
        h('td', {}, fmt.age(p.birth_date)),
        h('td', {}, p.visits),
        h('td', {}, p.last_visit ? fmt.date(p.last_visit) : '—')))))
    : empty(q ? 'Никого не найдено' : 'Пациентов пока нет'));
}

// ---------- Карточка пациента ----------
async function openPatient(patientId) {
  const { patient } = await api.get(`/api/patients/${patientId}`);
  currentPatient = patient;
  hideVisitForm();

  const genderAge = `${patient.gender === 'M' ? 'муж.' : 'жен.'}, ${fmt.age(patient.birth_date)} лет`;
  render('patient-title',
    h('h2', { style: 'margin-bottom:4px' }, patient.full_name),
    h('div', { class: 'small muted' },
      `${genderAge} · ИИН ${patient.iin} · группа крови ${patient.blood_type ?? '—'}`,
      patient.phone ? ` · ${patient.phone}` : ''),
    patient.allergies
      ? h('div', { style: 'margin-top:6px' }, h('span', { class: 'badge badge-critical' }, `аллергия: ${patient.allergies}`))
      : null);

  $('patient-card').classList.remove('hidden');
  $('patient-card').scrollIntoView({ block: 'start' });
  await loadCardRecords();
}

async function loadCardRecords() {
  const { records } = await api.get(`/api/patients/${currentPatient.id}/records`);
  render('card-records', records.length ? records.map(recordView) : empty('Записей нет'));
}

function closeCard() {
  currentPatient = null;
  hideVisitForm();
  $('patient-card').classList.add('hidden');
}

// ---------- Запись о визите ----------
// Имена полей совпадают с API (icd_code, per_day, ...), чтобы собрать тело запроса без переименований
function diagnosisRow() {
  return h('div', { class: 'dyn-row diagnosis' },
    h('input', { name: 'icd_code', placeholder: 'J06.9', required: true, maxlength: 10, pattern: '[A-Za-z]\\d{2}(\\.\\d{1,2})?', title: 'Код МКБ-10, например J06.9 или I10' }),
    h('input', { name: 'title', placeholder: 'Название диагноза', required: true, minlength: 2, maxlength: 255 }),
    h('button', { type: 'button', class: 'btn btn-danger btn-sm', 'aria-label': 'Удалить диагноз', onclick: (e) => removeRow(e, 'diagnoses') }, '×'));
}

function prescriptionRow() {
  return h('div', { class: 'dyn-row prescription' },
    h('input', { name: 'drug', placeholder: 'Препарат', required: true, minlength: 2, maxlength: 150 }),
    h('input', { name: 'dose', placeholder: 'Доза, напр. 500 мг', required: true, maxlength: 50 }),
    h('input', { name: 'per_day', type: 'number', min: 1, max: 6, placeholder: 'р/день', required: true }),
    h('input', { name: 'days', type: 'number', min: 1, max: 365, placeholder: 'дней', required: true }),
    h('button', { type: 'button', class: 'btn btn-danger btn-sm', 'aria-label': 'Удалить назначение', onclick: (e) => removeRow(e, 'prescriptions') }, '×'));
}

function removeRow(event, containerId) {
  // Хотя бы один диагноз должен остаться
  if (containerId === 'diagnoses' && $('diagnoses').children.length === 1) return;
  event.currentTarget.parentElement.remove();
}

// Строки формы → массив объектов { имя поля: значение }
function collectRows(containerId) {
  return [...$(containerId).children].map((row) => Object.fromEntries(
    [...row.querySelectorAll('input')].map((input) => [input.name, input.type === 'number' ? Number(input.value) : input.value.trim()]),
  ));
}

function showVisitForm(appointment) {
  visitAppointment = appointment;
  render('visit-title', appointment
    ? `Приём ${fmt.time(appointment.starts_at)}${appointment.reason ? ` — ${appointment.reason}` : ''}`
    : 'Запись о визите без записи на приём (консультация)');
  render('visit-errors');
  $('complaints').value = appointment?.reason ?? '';
  render('diagnoses', diagnosisRow());
  render('prescriptions');
  $('visit-form').classList.remove('hidden');
  $('complaints').focus();
}

function hideVisitForm() {
  visitAppointment = null;
  $('visit-form').classList.add('hidden');
}

async function startVisit(appointment) {
  await openPatient(appointment.patient_id);
  showVisitForm(appointment);
}

async function saveVisit(event) {
  event.preventDefault();
  const body = {
    complaints: $('complaints').value.trim(),
    diagnoses: collectRows('diagnoses').map((d) => ({ ...d, icd_code: d.icd_code.toUpperCase() })),
    prescriptions: collectRows('prescriptions'),
  };
  // С приёмом — сервер в одной транзакции создаст визит и отметит приём как состоявшийся
  if (visitAppointment) body.appointment_id = visitAppointment.id;
  else body.patient_id = currentPatient.id;

  render('visit-errors');
  try {
    await api.post('/api/records', body);
  } catch (err) {
    // Ошибки по строкам («diagnoses.0.icd_code») показываем списком над формой
    const details = Object.values(err.details || {});
    if (details.length) {
      render('visit-errors', h('div', { class: 'message error' }, h('ul', { style: 'margin:0;padding-left:18px' }, details.map((d) => h('li', {}, d)))));
    }
    throw err;
  }
  toast('Запись сохранена в медкарту');
  hideVisitForm();
  await Promise.all([loadCardRecords(), loadToday(), loadPatients()]);
}

// ---------- Запуск ----------
(async () => {
  const me = await initPage('doctor');
  render('doctor-info', `Кабинет врача · ${me.profile.specialty}, каб. ${me.profile.cabinet ?? '—'}`);

  $('close-card-btn').addEventListener('click', closeCard);
  $('new-visit-btn').addEventListener('click', () => showVisitForm(null));
  $('cancel-visit').addEventListener('click', hideVisitForm);
  $('add-diagnosis').addEventListener('click', () => $('diagnoses').append(diagnosisRow()));
  $('add-prescription').addEventListener('click', () => $('prescriptions').append(prescriptionRow()));
  $('visit-form').addEventListener('submit', action(saveVisit));

  // Фильтры записей и поиск пациентов
  $('appt-date').value = todayISO();
  $('appt-date').addEventListener('change', action(loadToday));
  $('appt-status').addEventListener('change', action(loadToday));
  $('appt-today').addEventListener('click', () => { $('appt-date').value = todayISO(); action(loadToday)(); });
  $('patient-search').addEventListener('input', debounce(action(loadPatients), 300));

  await Promise.all([loadToday(), loadPatients()]).catch((err) => toast(err.message, 'error'));
})().catch(() => { /* перенаправление на вход или свою страницу */ });
