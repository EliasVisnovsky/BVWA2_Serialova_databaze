/**
 * Registrační formulář: validace při psaní, odeslání na register.php bez přenačtení stránky
 * a zobrazení chyb (i těch, které zná jen server – např. "login už existuje") pod příslušným polem.
 * Pravidla jsou v js/validace.js (musí být načtený dřív).
 */
(function () {
  'use strict';

  const form = document.getElementById('registerFormEl');
  if (!form || !window.Validace) return;

  const V = window.Validace;
  const obecnaChyba = document.getElementById('registerAlert');
  const loginInfo = document.getElementById('loginInfo');
  const tlacitko = form.querySelector('button[type="submit"]');
  const textTlacitka = tlacitko ? tlacitko.textContent : 'Create Account';

  const PORADI = ['name', 'surname', 'email', 'phone_number', 'gender', 'pfp', 'reg_login', 'password'];
  let odesilani = false;

  // ---------- zobrazení chyb ----------

  function vstup(pole) {
    return form.elements[pole];
  }

  function najdiSkupinu(el) {
    if (!el) return null;
    const explicitni = el.closest('.form-group');
    if (explicitni) return explicitni;

    const rodic = el.parentElement;
    if (rodic && rodic.tagName === 'LABEL' && rodic.parentElement) {
      return rodic.parentElement;
    }
    return rodic;
  }

  function ukazChybu(pole, zprava) {
    const el = vstup(pole);
    if (!el) return;
    const skupina = najdiSkupinu(el);
    if (!skupina) return;

    let box = skupina.querySelector('.field-error');
    if (!box) {
      box = document.createElement('div');
      box.className = 'field-error';
      box.id = 'err-' + pole;
      skupina.appendChild(box);
    }
    box.textContent = zprava;
    el.classList.add('invalid');
    el.setAttribute('aria-invalid', 'true');
    el.setAttribute('aria-describedby', box.id);
  }

  function smazChybu(pole) {
    const el = vstup(pole);
    if (!el) return;
    const skupina = najdiSkupinu(el);
    const box = skupina ? skupina.querySelector('.field-error') : null;
    if (box) box.remove();
    el.classList.remove('invalid');
    el.removeAttribute('aria-invalid');
    el.removeAttribute('aria-describedby');
  }

  function ukazObecnou(zprava) {
    if (!obecnaChyba) {
      alert(zprava);
      return;
    }
    obecnaChyba.textContent = zprava;
    obecnaChyba.classList.remove('hidden');
  }

  function skryjObecnou() {
    if (!obecnaChyba) return;
    obecnaChyba.classList.add('hidden');
    obecnaChyba.textContent = '';
  }

  function ukazChyby(chyby) {
    const obecne = [];
    for (const [pole, zprava] of Object.entries(chyby)) {
      if (PORADI.includes(pole)) ukazChybu(pole, zprava);
      else obecne.push(zprava);
    }
    if (obecne.length) ukazObecnou(obecne.join(' '));
    const prvni = PORADI.find((p) => chyby[p]);
    if (prvni && vstup(prvni)) vstup(prvni).focus();
  }

  // ---------- kontrola jednoho pole ----------

  async function zkontroluj(pole) {
    const el = vstup(pole);
    if (!el) return null;
    if (pole === 'pfp') return V.validujFoto(el.files[0]);
    if (pole === 'gender') return V.validujPohlavi(el.value);
    return V.validujPole(pole, el.value);
  }

  async function zkontrolujAZobraz(pole) {
    const chyba = await zkontroluj(pole);
    if (chyba) ukazChybu(pole, chyba);
    else smazChybu(pole);
    return chyba;
  }

  PORADI.forEach((pole) => {
    const el = vstup(pole);
    if (!el) return;
    el.addEventListener(pole === 'pfp' || pole === 'gender' ? 'change' : 'blur', () => {
      if ((pole !== 'pfp' && pole !== 'gender') && el.value === '' && !el.classList.contains('invalid')) return;
      zkontrolujAZobraz(pole);
    });
    el.addEventListener('input', () => {
      if (el.classList.contains('invalid')) zkontrolujAZobraz(pole);
    });
  });

  // ---------- přepnutí Alpine.js zpět na Login a hláška o úspěchu ----------

  function prepniNaLogin() {
    const alpineRoot = form.closest('[x-data]');
    if (alpineRoot && alpineRoot._x_dataStack && alpineRoot._x_dataStack[0]) {
      alpineRoot._x_dataStack[0].mode = 'login';
    }
  }

  function zobrazUspech(zprava) {
    prepniNaLogin();
    if (!loginInfo) {
      alert(zprava);
      return;
    }
    loginInfo.textContent = zprava;
    loginInfo.className =
      'p-4 mb-6 font-black uppercase text-sm text-center border-2 rounded border-green-500 bg-green-500/10 text-green-400';
    loginInfo.classList.remove('hidden');
  }

  function hotovo(zprava) {
    const login = vstup('reg_login') ? vstup('reg_login').value : '';
    form.reset();
    PORADI.forEach(smazChybu);
    skryjObecnou();

    const loginInput = document.getElementById('login_user');
    if (loginInput) loginInput.value = login;

    zobrazUspech(zprava);
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (odesilani) return;
    skryjObecnou();

    const chyby = {};
    for (const pole of PORADI) {
      const chyba = await zkontrolujAZobraz(pole);
      if (chyba) chyby[pole] = chyba;
    }
    if (Object.keys(chyby).length) {
      const prvni = PORADI.find((p) => chyby[p]);
      if (prvni && vstup(prvni)) vstup(prvni).focus();
      return;
    }

    odesilani = true;
    if (tlacitko) {
      tlacitko.disabled = true;
      tlacitko.textContent = '…';
    }
    try {
      const odpoved = await fetch(form.getAttribute('action') || 'register.php', {
        method: 'POST',
        body: new FormData(form),
        headers: { Accept: 'application/json' },
      });
      let data = null;
      try { data = await odpoved.json(); } catch (_) { /* odpověď nebyla JSON */ }

      if (odpoved.ok && data && data.ok) hotovo(data.zprava);
      else if (data && data.chyby) ukazChyby(data.chyby);
      else ukazObecnou('Server vrátil neočekávanou odpověď (' + odpoved.status + '). Zkuste to prosím později.');
    } catch (_) {
      ukazObecnou('Nepodařilo se spojit se serverem. Zkontrolujte připojení a zkuste to znovu.');
    } finally {
      odesilani = false;
      if (tlacitko) {
        tlacitko.disabled = false;
        tlacitko.textContent = textTlacitka;
      }
    }
  });

  // Přesměrování zpět z register.php (varianta bez JS): ?registrace=ok
  if (new URLSearchParams(location.search).get('registrace') === 'ok') {
    zobrazUspech('Registrace proběhla úspěšně. Nyní se můžete přihlásit.');
    history.replaceState(null, '', location.pathname);
  }
})();