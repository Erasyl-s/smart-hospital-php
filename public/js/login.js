// Страница входа и регистрации пациента

function showError(text) {
  render('message', text ? h('div', { class: 'message error', role: 'alert' }, text) : null);
}

// Данные формы → объект { имя поля: значение }
const formData = (form) => Object.fromEntries(new FormData(form).entries());

// Проверки в браузере перед отправкой — чтобы сразу подсказать, не дожидаясь сервера.
// Возвращает ошибки по полям (в том же формате, что и сервер).
function checkRegisterForm(data) {
  const errors = {};
  if (!/\p{L}/u.test(data.password) || !/\d/.test(data.password)) {
    errors.password = 'Пароль должен содержать хотя бы одну букву и одну цифру';
  }
  if (data.password !== data.password2) {
    errors.password2 = 'Пароли не совпадают';
  }
  return errors;
}

async function submit(event, url) {
  event.preventDefault();
  const form = event.target;
  const button = form.querySelector('button[type=submit]');
  const data = formData(form);
  showError('');
  showFieldErrors(form);

  if (form.id === 'register-section') {
    const errors = checkRegisterForm(data);
    if (Object.keys(errors).length) {
      showFieldErrors(form, errors);
      return;
    }
    delete data.password2; // повтор пароля нужен только в браузере
  }

  button.disabled = true;
  try {
    const { user } = await api.post(url, data);
    location.href = HOME[user.role]; // каждая роль — на свою страницу
  } catch (err) {
    showError(err.message);
    showFieldErrors(form, err.details);
  } finally {
    button.disabled = false;
  }
}

$('login-section').addEventListener('submit', (e) => submit(e, '/api/auth/login'));
$('register-section').addEventListener('submit', (e) => submit(e, '/api/auth/register'));
$('r-birth_date').max = todayISO();
initTabs(() => showError(''));
render('page-tools', displaySettingsButton()); // тема и размер текста доступны и до входа

// Сюда перенаправляет common.js, если учётку заблокировали во время работы
if (new URLSearchParams(location.search).has('blocked')) {
  showError('Ваша учётная запись заблокирована администратором. Обратитесь в регистратуру.');
}

// Уже вошли — сразу на свою страницу
api.get('/api/auth/me')
  .then(({ user }) => { location.href = HOME[user.role]; })
  .catch(() => { /* не вошли — остаёмся на странице входа */ });
