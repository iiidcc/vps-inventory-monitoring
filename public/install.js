(() => {
  'use strict';
  const form = document.getElementById('wizard');
  const demo = form.dataset.preview === '1';
  const pages = [...form.querySelectorAll('section')];
  const steps = [...document.querySelectorAll('aside li')];
  const error = form.querySelector('[role=alert]');
  const actions = form.querySelector('.actions');
  const back = form.querySelector('.back');
  const next = form.querySelector('button[type=submit]');
  const field = name => form.elements.namedItem(name);
  const labels = [demo ? '开始演练' : '下一步：连接数据库', '检查连接与空库', '核对安装信息', demo ? '完成模拟安装' : '确认并安装'];
  let step = 0;
  let busy = false;
  form.noValidate = true;

  function show(n) {
    step = n;
    error.hidden = true;
    pages.forEach((page, i) => { page.hidden = i !== n; });
    steps.forEach((item, i) => {
      item.classList.toggle('done', i < n);
      item.firstElementChild.textContent = i < n ? '✓' : String(i + 1);
      if (i === n) item.setAttribute('aria-current', 'step');
      else item.removeAttribute('aria-current');
    });
    if (n === 3) {
      for (const name of ['site', 'url', 'admin']) {
        document.getElementById('summary-' + name).textContent = field(name).value;
      }
      document.getElementById('summary-database').textContent =
        field('db_host').value + ':' + field('db_port').value + ' / ' + field('db_name').value;
      field('confirm').checked = false;
    }
    back.hidden = n === 0;
    actions.hidden = n === 4;
    if (n === 4) clearSecrets();
    pages[n].querySelector('h2').focus({preventScroll: true});
    window.scrollTo(0, 0);
  }

  function clearSecrets() {
    form.querySelectorAll('input[type=password]').forEach(el => { el.value = ''; });
  }

  function validateProfile() {
    const password = field('password').value;
    if ([...password].length < 8 || new TextEncoder().encode(password).length > 72 || password.trim() !== password) {
      throw new Error('密码至少 8 个字符、最多 72 字节，不能有首尾空格。');
    }
    if (field('repeat').value !== password) throw new Error('两次密码不一致，请核对。');
    if (!/^[\p{L}\p{N}_.@-]{2,80}$/u.test(field('admin').value)) throw new Error('请核对管理员用户名格式。');
    const site = field('site').value;
    if (site.trim() !== site || /[<>]/.test(site)) throw new Error('站点名称不能有首尾空格或尖括号。');
  }

  function payload(action) {
    const body = new URLSearchParams({_token: field('_token').value, action});
    if (demo) {
      body.set('scenario', field('scenario').value);
      return body;
    }
    for (const name of ['db_host','db_port','db_name','db_user','db_pass']) body.set(name, field(name).value);
    if (action === 'install') {
      for (const name of ['site','url','admin','password','repeat']) body.set(name, field(name).value);
      if (field('confirm').checked) body.set('confirm', 'yes');
    }
    return body;
  }

  back.addEventListener('click', () => { if (!busy && step > 0) show(step - 1); });
  window.addEventListener('pagehide', clearSecrets);
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy || actions.hidden) return;
    error.hidden = true;
    for (const el of pages[step].querySelectorAll('input,select')) {
      if (!el.reportValidity()) return;
    }
    busy = true;
    next.disabled = back.disabled = true;
    const action = [null,'check',null,'install'][step];
    next.textContent = action === 'install' ? (demo ? '模拟安装中…' : '正在安装，请勿关闭…') : '检查中…';
    try {
      if (step === 2 && !demo) validateProfile();
      if (action) {
        const response = await fetch(form.action, {
          method: 'POST', body: payload(action), credentials: 'same-origin',
          headers: {Accept:'application/json'}, redirect: 'error', cache: 'no-store'
        });
        if (response.status === 419) throw new Error('会话已过期，请刷新页面后重试。');
        const result = await response.json();
        if (!response.ok || result.ok !== true) throw new Error(result.message || '请求被拒绝，请核对登录状态。');
      }
      show(step + 1);
    } catch (e) {
      if (e instanceof TypeError || e instanceof SyntaxError) {
        if (action === 'install' && !demo) {
          error.textContent = '安装结果未确认，请先查看登录页和安装锁，勿重复提交。';
          actions.hidden = true;
          clearSecrets();
        } else error.textContent = '连接中断或已退出登录，请刷新页面。';
      } else error.textContent = e.message;
      error.hidden = false;
    } finally {
      next.textContent = labels[step] || '';
      next.disabled = back.disabled = busy = false;
    }
  });
})();
