// Кабинет пациента: мои записи, запись к врачу, медкарта

let selectedSlot = null; // выбранное время: '2026-12-03 10:30:00'

// ---------- Мои записи ----------
async function loadAppointments() {
  const { upcoming, past } = await api.get('/api/appointments/my');

  render('upcoming', upcoming.length
    ? upcoming.map((a) => h('div', { class: 'list-item' },
      h('div', {},
        h('div', {}, h('strong', {}, fmt.weekday(a.starts_at)), `, ${fmt.time(a.starts_at)}`),
        h('div', {}, `${a.doctor_name} · ${a.specialty}`),
        h('div', { class: 'small muted' }, `Кабинет ${a.cabinet || '—'}${a.reason ? ` · ${a.reason}` : ''}`)),
      h('button', { class: 'btn btn-danger btn-sm', onclick: action(() => cancel(a)) }, 'Отменить')))
    : empty('Предстоящих записей нет'));

  render('past', past.length
    ? h('table', {},
      h('thead', {}, h('tr', {}, h('th', {}, 'Дата'), h('th', {}, 'Врач'), h('th', {}, 'Статус'))),
      h('tbody', {}, past.slice(0, 20).map((a) => h('tr', {},
        h('td', {}, fmt.dateTime(a.starts_at)),
        h('td', {}, `${a.doctor_name}, ${a.specialty}`),
        h('td', {}, statusBadge(a.status))))))
    : empty('Пока нет'));
}

async function cancel(appointment) {
  if (!confirm(`Отменить запись на ${fmt.dateTime(appointment.starts_at)}?`)) return;
  await api.patch(`/api/appointments/${appointment.id}/cancel`);
  toast('Запись отменена');
  await Promise.all([loadAppointments(), loadSlots()]);
}

// ---------- Запись к врачу: специальность → врач → дата → время ----------
async function loadSpecialties() {
  const { specialties } = await api.get('/api/doctors/specialties');
  $('specialty').append(...specialties.map((s) => h('option', { value: s }, capitalize(s))));
}

async function onSpecialtyChange() {
  const specialty = $('specialty').value;
  const select = $('doctor');
  select.disabled = !specialty;
  render(select, h('option', { value: '' }, specialty ? '— выберите врача —' : '— сначала специальность —'));
  if (specialty) {
    // encodeURIComponent — кириллица и спецсимволы в адресе передаются правильно
    const { doctors } = await api.get(`/api/doctors?specialty=${encodeURIComponent(specialty)}`);
    select.append(...doctors.map((d) => h('option', { value: d.id }, `${d.full_name} (каб. ${d.cabinet || '—'})`)));
  }
  await loadSlots();
}

async function loadSlots() {
  selectedSlot = null;
  $('book-btn').disabled = true;
  const doctorId = $('doctor').value;
  const date = $('date').value;
  if (!doctorId || !date) {
    render('slots', h('span', { class: 'muted small' }, 'Выберите врача и дату'));
    return;
  }
  const { slots } = await api.get(`/api/doctors/${doctorId}/slots?date=${date}`);
  if (!slots.length) {
    render('slots', h('span', { class: 'muted small' }, 'Нет свободного времени в этот день — выберите другую дату'));
    return;
  }
  render('slots', slots.map((slot) => h('button', {
    type: 'button',
    class: 'slot',
    onclick: (e) => {
      document.querySelectorAll('.slot').forEach((b) => b.classList.remove('selected'));
      e.currentTarget.classList.add('selected');
      selectedSlot = slot;
      $('book-btn').disabled = false;
    },
  }, fmt.time(slot))));
}

async function book(event) {
  event.preventDefault();
  if (!selectedSlot) return;
  try {
    await api.post('/api/appointments', {
      doctor_id: Number($('doctor').value),
      starts_at: selectedSlot,
      reason: $('reason').value.trim(),
    });
    toast(`Вы записаны на ${fmt.dateTime(selectedSlot)}`);
    $('reason').value = '';
  } finally {
    // И при успехе, и при ошибке (слот заняли) обновляем списки
    await Promise.all([loadAppointments(), loadSlots()]);
  }
}

// ---------- Медкарта ----------
async function loadRecords() {
  const { records } = await api.get('/api/records/my');
  render('records', records.length ? records.map(recordView) : empty('Записей в медкарте пока нет'));
}

// ---------- Запуск ----------
(async () => {
  await initPage('patient');
  $('date').min = todayISO();
  $('date').value = todayISO();
  $('specialty').addEventListener('change', action(onSpecialtyChange));
  $('doctor').addEventListener('change', action(loadSlots));
  $('date').addEventListener('change', action(loadSlots));
  $('booking').addEventListener('submit', action(book));

  await Promise.all([loadAppointments(), loadSpecialties(), loadRecords()])
    .catch((err) => toast(err.message, 'error'));
})().catch(() => { /* перенаправление на вход или свою страницу */ });
