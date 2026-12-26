// Notice centre mounts only on the owner's two desk routes. Never contacts a provider.
(() => {
  'use strict';
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({
    '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'
  })[c]);
  const statusNames = {pending:'待投递', retry:'待重试', sending:'投递中', failed:'失败', uncertain:'结果未知', cancelled:'已取消', sent:'已投递', expired:'已过期'};
  const kinds = {restock:'补货', price:'降价'};
  const scopes = {member:'个人订阅提醒（会员）', guest:'个人订阅提醒（游客）', public:'全站补货提醒'};
  const destinations = {tg:'Chat ID', ft:'SendKey', email:'收件邮箱', bark:'设备 Key', pushplus:'Token'};
  const options = (map, current) => Object.entries(map).map(([k, v]) =>
    `<option value="${esc(k)}"${String(current) === k ? ' selected' : ''}>${esc(v)}</option>`).join('');
  const checked = v => v ? ' checked' : '';
  const icons = {
    tg:'M3 11 21 4l-4 16-6-5-3 3v-5l8-5-6 6',
    tg_channel:'M4 10h4l11-6v16l-11-6H4z M8 14l2 6H7l-2-6 M22 10v4',
    ft:'M6 4h12a3 3 0 0 1 3 3v8a3 3 0 0 1-3 3h-7l-5 3v-3a3 3 0 0 1-3-3V7a3 3 0 0 1 3-3Z M8 9h8 M8 13h5',
    email:'M3 5h18v14H3z M3 6l9 7 9-7',
    bark:'M6 16v-6a6 6 0 0 1 12 0v6l2 2H4z M10 21h4 M12 2v2 M2 10q0-4 2-6 M22 10q0-4-2-6',
    pushplus:'M12 3a9 9 0 1 1 0 18 9 9 0 1 1 0-18 M8 12h8 M12 8v8',
    wecom:'M3 11a8 7 0 1 1 8 7H9l-4 2 1-4a7 7 0 0 1-3-5 M8 10h.25 M13 10h.25 M20 12q4 3 0 6v3l-4-1h-3',
    dingtalk:'M4 3l16 6-5 7h3l-8 6 2-7H9l-3-4 6 1-6-5 6 2z',
    feishu:'M4 15 20 4l-3 10-6 6-8-2 8-4 6-6 M3 6l6 2-3 3z',
    webhook:'M9 6a3 3 0 1 0 6 0 3 3 0 1 0-6 0 M2 17a3 3 0 1 0 6 0 3 3 0 1 0-6 0 M16 17a3 3 0 1 0 6 0 3 3 0 1 0-6 0 M6 14l4-6 M14 8l4 6 M8 17h8',
    user:'M5 21a7 7 0 0 1 14 0 M8 8a4 4 0 1 0 8 0 4 4 0 1 0-8 0',
    lock:'M5 10h14v11H5z M8 10V7a4 4 0 0 1 8 0v3 M12 14v3',
    close:'M6 6l12 12 M18 6 6 18',
    preview:'M2 12Q12-3 22 12 12 27 2 12 M9 12a3 3 0 1 0 6 0 3 3 0 1 0-6 0',
    settings:'M4 7h4m4 0h8M4 17h8m4 0h4M8 7a2 2 0 1 0 4 0 2 2 0 1 0-4 0 M12 17a2 2 0 1 0 4 0 2 2 0 1 0-4 0'
  };
  const icon = k => `<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="${icons[k] || icons.bark}"/></svg>`;
  const logo = c => `<span class="nc-logo" data-code="${esc(c.code)}">${icon(c.code)}</span>`;
  const personal = c => c.scope === 'personal';
  const emptyQuery = () => ({channel:'', scope:'', kind:'', status:'', q:'', page:1});
  const label = (name, input) => `<label class="nc-field"><span>${esc(name)}</span>${input}</label>`;
  function card(c) {
    const name = esc(c.name), id = esc(c.code);
    const required = c.fields.filter(f=>f.required);
    const missing = required.filter(f=>!f.set).map(f=>f.label);
    const reason = !c.configured && missing.length ? '缺少：'+missing.join('、') : c.message;
    const siteState = !c.site_enabled?'已关闭':!c.site_ready?'待配置':c.enabled?'已开启':'渠道已关闭';
    return `<article class="panel nc-card" data-channel="${id}">
      <div class="nc-row">${logo(c)}<h3>${name}</h3>
        <button type="button" class="nc-switch" role="switch" aria-checked="${!!c.enabled}" aria-label="启用${name}" data-act="toggle" title="${c.enabled?'关闭':'启用'}${name}"></button>
      </div>
      <div class="nc-state"><span class="nc-tag ${c.configured?'good':'warn'}">${!c.configured?'待配置':required.length?'已配置':'无必填项'}</span>
        <span>渠道${c.enabled?'已开启':'已关闭'}</span></div>
      <p>${esc(reason)}</p>
      ${personal(c)?`<small>我的收件信息：${!c.configured?'未检查':c.personal_ready?'格式正确':'待填写或检查'}</small>
        <small>全站补货提醒：${siteState}</small>`:''}
      <div class="nc-actions"><button type="button" data-act="edit">${icon('settings')}配置</button>
        <button type="button" data-act="try">${icon('preview')}预览</button></div>
    </article>`;
  }
  function channelField(f) {
    const name = esc(f.key), id = 'nc-f-'+name;
    const secret = f.secret || f.type === 'password';
    const source = f.source === 'site' ? '后台设置' : f.source === 'env' ? '服务器配置' : '';
    const ph = f.set ? '已设置，留空保留' : '请输入'+f.label;
    const input = f.type === 'select'
      ? `<select id="${id}" name="${name}">${options(Object.fromEntries((f.options||[]).map(o=>[o.value,o.label])), f.value)}</select>`
      : `<input id="${id}" name="${name}" type="${secret?'password':'text'}" autocomplete="${secret?'new-password':'off'}" spellcheck="false" placeholder="${esc(ph)}" value="${secret?'':esc(f.value)}">`;
    return `<div class="nc-field"><div class="nc-row">
      <label for="${id}">${esc(f.label)}${f.required?'<em>启用渠道必填</em>':/^site_[a-z]+$/.test(f.key)?'<em>开启全站补货提醒时必填</em>':''}</label>
      <span class="nc-source">${source}</span>
      ${f.set && f.source==='site' ? `<label class="nc-check"><input type="checkbox" data-clear="${name}">清除</label>`:''}
      </div>${input}${f.hint?`<small>${esc(f.hint)}</small>`:''}</div>`;
  }
  function previewForm(channels, fixed, expanded) {
    const channel = fixed || channels[0];
    return `<details class="nc-preview"${expanded?' open':''}><summary>消息预览</summary>
      <small>这里只看消息样式和收件信息格式，不会发送，也不会更改提醒设置。</small>
      <div class="nc-fields">
        ${fixed?'':label('通知渠道', `<select name="previewChannel">${options(Object.fromEntries(channels.map(c=>[c.code,c.name])),channel.code)}</select>`)}
        ${label('提醒范围',`<select name="previewScope">${options({personal:'个人订阅提醒',site:'全站补货提醒'},personal(channel)?'personal':'site')}</select>`)}
        <div class="nc-field" data-preview-kinds>
          <span>预览内容（可多选）</span>
          <div class="nc-checks" role="group" aria-label="预览内容">
            ${Object.entries(kinds).map(([k,name])=>`<label class="nc-check"><input type="checkbox" name="previewKind" value="${k}" checked>${name}</label>`).join('')}
          </div>
        </div>
        ${label('套餐 ID（选填）','<input inputmode="numeric" maxlength="16" placeholder="留空使用示例套餐" name="previewProduct">')}
        ${label('临时收件信息（选填）','<input type="password" maxlength="254" autocomplete="new-password" placeholder="留空检查我的收件信息" name="previewTarget">')}
      </div>
      <small class="nc-tip" data-preview-hint></small>
      <button class="button" type="button" data-act="preview">${icon('preview')}生成预览</button>
      <div class="nc-result" aria-live="polite"></div>
    </details>`;
  }
  function settingsForm(data) {
    const p = data.policy;
    return `<form class="nc-editor" data-form="settings" autocomplete="off">
      <div class="panel nc-pane"><h2>消息模板</h2>
        <small>不填写网址。系统会在末尾统一追加一条站内购买链接，留空恢复默认模板。</small>
        ${Object.entries(kinds).map(([k, name])=>`
          ${label(name+'提醒',`<textarea rows="5" maxlength="5000" name="${k}Template" placeholder="使用默认模板">${esc(data.templates[k])}</textarea>`)}
          <div class="nc-tokens">${['商家名称','套餐名称','机房位置',...(k==='price'?['原价格','当前价格','币种','周期']:['月付价格','年付价格','优惠码']),'检测时间','购买链接'].map(x=>`<button type="button" data-act="insert" data-for="${k}Template">{${x}}</button>`).join('')}</div>`).join('')}
      </div>
      <div class="panel nc-pane"><h2>投递策略</h2>
        <div class="nc-checks">${Object.entries(kinds).map(([k,n])=>`<label class="nc-check"><input type="checkbox" name="${k}"${checked(p[k])}>${n}提醒</label>`).join('')}</div>
        <small>两项可同时开启。缺货变有货时只提醒补货；一直有货时，价格下降且符合个人订阅条件才提醒降价。关闭补货提醒也会停止全站补货提醒。</small>
        ${label('全局免打扰时段',`<input name="quiet" maxlength="11" value="${esc(p.quiet)}" placeholder="例如 23:00-07:00，留空关闭">`)}
        <div class="nc-fields">
          ${label('有效期（分钟）',`<input type="number" min="5" max="30" required name="lifetime" value="${esc(p.lifetime)}">`)}
          ${label('最多尝试次数',`<select name="attempts">${options({1:'1 次',2:'2 次',3:'3 次'},p.attempts)}</select>`)}
        </div>
        ${previewForm(data.channels,null,true)}
      </div>
      <div class="panel nc-save"><span class="nc-dirty"></span><div class="nc-error" role="alert"></div><button class="button primary" type="submit">保存模板与策略</button></div>
    </form>`;
  }
  function queuePanel(data, q) {
    const names = Object.fromEntries(data.channels.map(c=>[c.code,c.name]));
    const filters = [['channel','全部渠道',names],['scope','全部范围',scopes],['kind','全部事件',kinds],['status','全部状态',statusNames]];
    const last = Math.max(1,Math.ceil(data.total / data.per_page));
    return `<div class="panel nc-queue">
      <div class="nc-stats">${Object.entries({all:'全部',...statusNames}).map(([k,title])=>`<button type="button" data-act="status" data-key="${k}" aria-pressed="${(q.status||'all')===k}">${title}<b>${esc(data.counts[k]||0)}</b></button>`).join('')}</div>
      <form class="nc-filter" data-form="filter">
        <input type="search" maxlength="100" name="q" value="${esc(q.q)}" aria-label="搜索任务" placeholder="套餐名、套餐 ID 或任务号">
        ${filters.map(([k,name,map])=>`<select name="${k}" aria-label="${name}">${options({'':name,...map},q[k])}</select>`).join('')}
        <button type="submit" class="button primary">查询</button><button type="button" class="button" data-act="reset">重置</button>
      </form>
      ${data.items.length ? `<div class="nc-log nc-column"><span>任务 / 套餐</span><span>渠道 / 提醒范围</span><span>状态 / 原因</span><span>尝试次数 / 下次投递</span><span>更新于</span><span></span></div>`:'<div class="empty">暂无匹配的投递记录</div>'}
      ${data.items.map((item,i)=>`<div class="nc-log">
        <div><b>${esc(item.product || '套餐 #'+item.product_id)}</b><small>#${esc(item.id)} · ${esc(kinds[item.kind]||item.kind)}</small></div>
        <div>${esc(names[item.channel]||item.channel)}<small>${esc(scopes[item.scope]||item.scope)}</small></div>
        <div><span class="nc-tag ${item.status==='sent'?'good':['failed','uncertain'].includes(item.status)?'warn':''}">${esc(statusNames[item.status]||item.status)}</span>
        <small>${esc(item.reason)}</small></div>
        <div>${esc(item.attempts)} 次<small>${esc(item.next_at || '—')}</small></div>
        <div>${esc(item.updated_at)}</div>
        <button type="button" class="text" data-act="detail" data-index="${i}">详情</button>
      </div>`).join('')}
      <div class="nc-page">共 ${esc(data.total)} 条 · ${esc(data.page)} / ${last}
        <button type="button" class="button" data-act="prev"${data.page<=1?' disabled':''}>上一页</button>
        <button type="button" class="button" data-act="next"${data.page>=last?' disabled':''}>下一页</button>
      </div></div>`;
  }

  class NoticeCenter {
    constructor(root) {
      this.root = root;
      this.life = new AbortController();
      this.tab = root.dataset.noticeCenter === 'alerts' ? 'alerts' : 'channels';
      this.query = emptyQuery();
      this.busy = false;
      this.dirty = false;
      this.$ = selector => root.querySelector(selector);
      root.addEventListener('click', e => {
        const button = e.target.closest('[data-act]');
        if (button && !this.busy) this.click(button);
      });
      // Enter inside preview inputs must not submit the enclosing settings form.
      root.addEventListener('keydown', e => {
        if (e.key !== 'Enter' || e.isComposing || !e.target.matches('.nc-preview input')) return;
        e.preventDefault();
        if (!this.busy && !e.repeat) this.preview(e.target.form);
      });
      root.addEventListener('input', e => {
        const el = e.target, form = el.form;
        if (!form || form.dataset.form === 'filter') return;
        if (!el.closest('.nc-preview')) this.markDirty(true);
        const result = form.querySelector('.nc-result');
        if (result) result.replaceChildren();
        if (el.dataset.clear) form.elements.namedItem(el.dataset.clear).disabled = el.checked;
        if (el.name === 'previewChannel' || el.name === 'previewScope') this.syncPreview(form);
      });
      root.addEventListener('submit', e => {
        e.preventDefault();
        if (this.busy) return;
        const form = e.target;
        if (form.dataset.form === 'filter') return this.load({...Object.fromEntries(new FormData(form)),page:1});
        if (form.dataset.form === 'settings') {
          const f = form.elements;
          this.post({action:'settings',templates:this.templates(form),policy:{
            restock:f.restock.checked, price:f.price.checked, quiet:f.quiet.value.trim(),
            lifetime:Number(f.lifetime.value), attempts:Number(f.attempts.value)
          }});
        } else if (form.dataset.form === 'channel') {
          const config = this.fields(form);
          if (config.clear.length && !window.confirm('清除所选后台设置？清除后可能改用服务器上已有的配置。')) return;
          this.post({action:'save',channel:this.current.code,...config,enabled:form.elements.enabled.checked});
        }
      });
      document.addEventListener('notice-center-refresh', () => {
        if (root.isConnected && !this.busy && this.leave()) this.load();
      }, {signal:this.life.signal});
      this.load();
    }
    markDirty(state) {
      if (this.dirty === state) return;
      this.dirty = state;
      const text = this.$('.nc-dirty');
      if (text) text.textContent = state ? '未保存' : '';
      document.dispatchEvent(new CustomEvent('notice-center-dirty',{detail:state}));
    }
    leave() {
      if (this.dirty && !window.confirm('放弃尚未保存的修改？')) return false;
      this.markDirty(false);
      return true;
    }
    dispose() {
      this.life.abort();
      clearTimeout(this.toastTimer);
      this.root.replaceChildren();
    }
    async request(payload, query) {
      const signal = this.life.signal;
      const controller = new AbortController();
      const abort = () => controller.abort();
      signal.addEventListener('abort',abort,{once:true});
      const timeout = setTimeout(abort, 20000);
      try {
        const r = await fetch('/api/notice-center' + (query?'?'+new URLSearchParams(query):''), {
          method:payload?'POST':'GET', credentials:'same-origin', redirect:'error',
          signal:controller.signal, cache:'no-store', headers:{Accept:'application/json',
            'X-CSRF-TOKEN':document.querySelector('#desk').dataset.csrf,
            ...(payload?{'Content-Type':'application/json'}:{})},
          body:payload?JSON.stringify(payload):undefined
        });
        if ([401,419].includes(r.status)) throw Error('登录状态已过期，请重新登录。');
        if (r.status === 403) throw Error('当前账号无权管理通知。');
        const result = await r.json().catch(()=>null);
        if (!result || !r.ok || result.ok === false) {
          throw Error(r.status < 500 && result?.message || '服务暂时不可用，请刷新核实。');
        }
        return result;
      } catch (e) {
        if (e.name === 'AbortError' || e.name === 'TypeError') throw Error(payload?'请求未确认，请先刷新核实结果。':'无法读取通知中心，请稍后重试。');
        throw e;
      } finally {
        clearTimeout(timeout);
        signal.removeEventListener('abort',abort);
      }
    }
    lock(state) {
      this.busy = state;
      this.root.setAttribute('aria-busy',String(state));
      for (const el of this.root.querySelectorAll(state ? 'button:enabled, input:enabled, select:enabled, textarea:enabled' : '[data-nc-lock]')) {
        el.disabled = state;
        el.toggleAttribute('data-nc-lock',state);
      }
    }
    async load(query=this.query, message='') {
      this.lock(true);
      if (!this.data) this.root.innerHTML = '<div class="panel empty" role="status">正在读取通知中心…</div>';
      try {
        const data = await this.request(null,query);
        if (this.life.signal.aborted) return;
        if (!Array.isArray(data.channels) || !data.channels.length || !data.policy || !data.templates || !data.counts || !Array.isArray(data.items)) {
          throw Error('通知中心数据不完整，请刷新重试。');
        }
        this.data = data;
        this.current = null;
        this.query = {...query,page:data.page};
        this.render();
        if (message) this.toast(message);
      } catch (e) {
        if (this.life.signal.aborted) return;
        this.data = null;
        this.root.innerHTML = `<div class="panel empty"><p role="alert">${esc(message)} ${esc(e.message)}</p><button class="button" data-act="reload">重新读取</button></div>`;
      } finally { this.lock(false); }
    }
    async post(payload) {
      this.lock(true);
      const error = this.$('dialog .nc-error') || this.$('.nc-editor .nc-error') || this.$('.nc-error');
      error.textContent = '';
      try {
        const result = await this.request(payload);
        if (this.life.signal.aborted) return;
        if (payload.action === 'preview') {
          const selected = [payload.kind].flat(), previews = result.previews || [result];
          if (!result.simulation || !Array.isArray(previews) || previews.length !== selected.length
              || previews.some((item,i)=>typeof item?.body !== 'string' || (item.kind && item.kind !== selected[i]))) {
            throw Error('未能生成所选预览，请刷新页面后重试。');
          }
          const area = this.$('.nc-result');
          area.innerHTML = `<p class="nc-tag good">预览结果 · 未发送</p>
            ${previews.map(item=>`<h3>${esc(item.title)}</h3><p class="nc-body">${esc(item.body)}</p>`).join('')}
            <ul>${(result.checks || []).map(text=>`<li>${esc(text)}</li>`).join('')}</ul>`;
          area.scrollIntoView({block:'nearest'});
          return;
        }
        this.markDirty(false);
        this.$('dialog')?.close();
        this.current = null;
        document.dispatchEvent(new Event('notice-center-saved'));
        await this.load(this.query,result.message || '设置已保存');
      } catch (e) {
        if (this.life.signal.aborted) return;
        const target = payload.action === 'preview' ? this.$('.nc-result') : error;
        target.textContent = e.message;
        target.scrollIntoView({block:'nearest'});
      } finally { this.lock(false); }
    }
    toast(message) {
      const toast = this.$('.nc-toast');
      toast.textContent = message;
      clearTimeout(this.toastTimer);
      this.toastTimer = setTimeout(()=>toast.replaceChildren(),3500);
    }
    render() {
      const data = this.data;
      const enabled = data.channels.filter(c=>c.enabled).length;
      const group = (isPersonal,title,note) => `<section class="nc-group"><div class="nc-row"><h2>${title}</h2><span>${note}</span></div>
        <div class="nc-grid">${data.channels.filter(c=>personal(c)===isPersonal).map(card).join('')}</div></section>`;
      const tabs = {channels:'通知渠道',settings:'模板与策略',alerts:'队列与记录'};
      this.root.innerHTML = `<div class="panel nc-top">
          <div class="nc-tabs">${Object.entries(tabs).map(([key,title])=>`<button type="button" data-act="tab" data-tab="${key}" aria-pressed="${this.tab===key}">${title}</button>`).join('')}
            <a href="/user#profile">${icon('user')}通知偏好</a>
          </div>
          <div class="nc-summary">
            <span class="nc-mode${data.preview?' sandbox':''}">${icon('lock')}${data.preview?'当前不发送通知':data.alerts_enabled?'全局投递已开启':'全局投递已关闭'}</span>
            <span>渠道开启 <b>${enabled} / ${data.channels.length}</b></span>
            <span>监控 <b>${data.monitor_enabled?'已开启':'已关闭'}</b></span>
            <span>投递任务 <b>${data.worker_ready?'就绪':'未就绪'}</b></span>
            <span title="由服务器设置，页面不可修改">全局开关（只读） <b>${data.alerts_enabled?'已开启':'已关闭'}</b></span>
          </div>
        </div>
        <div class="nc-error" role="alert"></div>
        <div class="nc-toast" role="status"></div>
        ${this.tab==='alerts'?queuePanel(data,this.query):this.tab==='settings'?settingsForm(data):
          group(true,'个人渠道','个人订阅提醒只发给订阅该套餐的用户，可提醒补货或降价。每个渠道还可单独开启全站补货提醒。')+
          group(false,'公共渠道','只向指定频道、群聊或 Webhook 发送全站补货提醒，不发送个人订阅提醒。')}
      `;
      if (this.tab === 'settings') this.syncPreview(this.$('.nc-editor'));
    }
    openDialog(title, contents, buttons, type) {
      this.$('dialog')?.remove();
      const dialog = document.createElement('dialog');
      dialog.className = 'nc-dialog';
      dialog.setAttribute('aria-labelledby','nc-title');
      dialog.innerHTML = `<form autocomplete="off" data-form="${type}">
          <div class="nc-head"><h2 id="nc-title">${title}</h2><button type="button" class="ghost" aria-label="关闭弹窗" data-act="close">${icon('close')}</button></div>
          <div class="nc-scroll">${contents}</div>
          <div class="nc-error" role="alert"></div>
          <div class="nc-foot"><span class="nc-dirty"></span>${buttons}</div>
        </form>`;
      dialog.addEventListener('cancel',e=>{e.preventDefault();this.dismiss()});
      this.root.append(dialog);
      dialog.showModal();
      return dialog;
    }
    dismiss() {
      if (this.busy || !this.leave()) return;
      this.$('dialog').close();
      this.$('dialog').remove();
      this.current = null;
    }
    edit(c, preview) {
      this.current = c;
      const isExtra = f => /^(pushplus_topic|bark_host)/.test(f.key);
      const base = c.fields.filter(f=>!f.key.startsWith('site_') && !isExtra(f));
      const site = [...c.fields.filter(f=>f.key.startsWith('site_')), ...c.fields.filter(isExtra)];
      const note = this.data.preview ? '当前不对外发送消息，请勿填写真实密钥。' : '密钥不回显，留空保留原值。';
      const service = personal(c) ? ({
        email: '<div class="nc-divider"><h3>SMTP 发件服务</h3><small>网站用这套设置发送邮件。使用服务器已有配置时，无需在后台填写发件信息；自行配置时请填全必填项。</small></div>',
        tg: '<div class="nc-divider"><h3>Telegram 发送服务</h3></div>'
      }[c.code] || '') : '<div class="nc-divider"><h3>全站补货提醒</h3><small>这是公共渠道。符合条件的公开套餐补货时，消息只发到下方指定的位置，不发给所有用户，也不发送降价提醒。</small></div>';
      const values = `<div class="nc-config">
        <div class="nc-row"><label class="nc-check"><input type="checkbox" name="enabled"${checked(c.enabled)}>启用此渠道</label>
          <span class="nc-tag ${c.configured?'good':'warn'}">${esc(c.message)}</span></div>
        ${personal(c)?`<small>关闭此渠道后，两种提醒都不会通过它发送。</small>
          <div class="nc-divider"><h3>个人订阅提醒</h3>
            <small>只提醒用户订阅的套餐，按订阅条件发送补货或降价消息。用户在 <a class="text" href="/user#profile">通知偏好</a> 填写自己的${destinations[c.code]}。只发这类消息时，无需开启全站补货提醒。</small>
          </div>`:''}
        ${service}${base.map(channelField).join('')}
        ${site.length?`<div class="nc-divider nc-extra">${site.map(channelField).join('')}
          <small class="nc-tip">关闭全站补货提醒不影响个人订阅提醒。两处使用相同的收件信息时，同一次补货可能收到两条提醒。</small></div>`:''}
      </div>`;
      const sample = previewForm(null,c,preview);
      const dialog = this.openDialog(`${logo(c)}${esc(c.name)} · ${preview?'消息预览':'渠道配置'}`,
        `<div class="nc-note">${icon('lock')}${note}</div>${preview?sample+values:values+sample}`,
        '<button type="button" class="button" data-act="close">取消</button><button class="button primary" type="submit">保存配置</button>','channel');
      this.syncPreview(dialog.querySelector('form'));
    }
    detail(item) {
      this.item = item;
      const rows = {
        '套餐':(item.product||'—')+' · #'+item.product_id,'事件':(kinds[item.kind]||item.kind)+' · #'+item.event_id,
        '通知渠道':this.channel(item.channel)?.name||item.channel,'提醒范围':scopes[item.scope]||item.scope,
        '任务状态':statusNames[item.status]||item.status,'原因':item.reason,'尝试次数':item.attempts,
        '下次投递':item.next_at,'创建时间':item.created_at,'更新时间':item.updated_at
      };
      this.openDialog('投递任务 #'+esc(item.id),
        `<dl class="nc-data">${Object.entries(rows).map(([k,v])=>`<dt>${k}</dt><dd>${esc(v==null||v===''?'—':v)}</dd>`).join('')}</dl>`,
        `<button type="button" class="button" data-act="close">关闭</button>
         ${item.can_cancel?'<button type="button" class="button danger" data-act="cancel">取消投递</button>':''}
         ${item.can_retry?'<button type="button" class="button primary" data-act="retry">重新排队</button>':''}`,'detail');
    }
    channel(code) { return this.data.channels.find(c=>c.code===code); }
    syncPreview(form) {
      const f = form.elements, c = this.current || this.channel(f.previewChannel.value);
      if (!personal(c)) f.previewScope.value = 'site';
      f.previewScope.disabled = !personal(c);
      const site = f.previewScope.value === 'site';
      form.querySelector('[data-preview-kinds]').hidden = site;
      for (const input of f.previewKind) input.disabled = site;
      f.previewTarget.closest('label').hidden = site;
      f.previewTarget.value = '';
      form.querySelector('[data-preview-hint]').textContent = site
        ? '只预览公开套餐的补货消息，使用渠道中指定的收件设置，无需订阅。'
        : `只提醒已订阅的套餐。可临时填写${destinations[c.code]}，留空时检查当前账号的收件信息。`;
    }
    fields(form) {
      const fields = {}, clear = Array.from(form.querySelectorAll('[data-clear]:checked'),el=>el.dataset.clear);
      for (const field of this.current.fields) {
        const value = form.elements.namedItem(field.key).value;
        if (!clear.includes(field.key) && value !== '' && (field.secret || value !== String(field.value??''))) fields[field.key] = value;
      }
      return {fields,clear};
    }
    templates(form) {
      return {restock:form.elements.restockTemplate.value, price:form.elements.priceTemplate.value};
    }
    preview(form) {
      const f = form.elements;
      const id = f.previewProduct.value.trim();
      if (id && (!/^[1-9]\d*$/.test(id) || !Number.isSafeInteger(Number(id)))) {
        this.$('.nc-result').textContent = '请填写有效的套餐 ID，或留空使用示例套餐。';
        f.previewProduct.focus();
        return;
      }
      const selected = f.previewScope.value === 'site' ? ['restock']
        : Array.from(form.querySelectorAll('[name="previewKind"]:checked'), el=>el.value);
      if (!selected.length) {
        this.$('.nc-result').textContent = '请至少勾选一项要预览的提醒。';
        f.previewKind[0].focus();
        return;
      }
      const payload = {action:'preview', channel:this.current?.code || f.previewChannel.value,
        kind:selected.length === 1 ? selected[0] : selected, scope:f.previewScope.value,
        ...(this.current?this.fields(form):{templates:this.templates(form)})};
      if (id) payload.product_id = Number(id);
      if (payload.scope === 'personal' && f.previewTarget.value) payload.target = f.previewTarget.value;
      this.post(payload);
    }
    click(button) {
      const {act,tab,index,key} = button.dataset;
      if (act === 'reload') return this.load();
      const c = this.channel(button.closest('[data-channel]')?.dataset.channel);
      switch (act) {
        case 'tab':
          if (this.tab === tab || !this.leave()) return;
          if (tab === 'alerts' || this.tab === 'alerts') {
            if (tab === 'settings') openSettings = true;
            location.hash = tab === 'alerts' ? 'alerts' : 'channels';
          } else {
            this.tab = tab;
            this.render();
          }
          break;
        case 'toggle': this.post({action:'toggle',channel:c.code,enabled:!c.enabled}); break;
        case 'edit': case 'try': this.edit(c,act==='try'); break;
        case 'close': this.dismiss(); break;
        case 'preview': this.preview(button.form); break;
        case 'insert': {
          const field = button.form.elements.namedItem(button.dataset.for);
          if (field.value.length - (field.selectionEnd-field.selectionStart) + button.textContent.length > field.maxLength) return;
          field.setRangeText(button.textContent,field.selectionStart,field.selectionEnd,'end');
          field.dispatchEvent(new Event('input',{bubbles:true}));
          field.focus();
          break;
        }
        case 'status': this.load({...this.query,status:key==='all'?'':key,page:1}); break;
        case 'reset': this.load(emptyQuery()); break;
        case 'prev': case 'next': this.load({...this.query,page:Number(this.data.page)+(act==='next'?1:-1)}); break;
        case 'detail': this.detail(this.data.items[index]); break;
        case 'retry': case 'cancel': {
          const item = this.item;
          if (window.confirm(`确认${act==='retry'?'重新排队':'取消投递'}任务 #${item.id}？`)) {
            this.post({action:act,queue:item.queue,id:item.id});
          }
          break;
        }
      }
    }
  }

  let mounted = null, openSettings = false;
  function mount() {
    const node = document.querySelector('#desk [data-notice-center]');
    if (node === mounted?.root) return;
    mounted?.dispose();
    mounted = node ? new NoticeCenter(node) : null;
    if (mounted && openSettings) {
      mounted.tab = 'settings';
      openSettings = false;
    }
  }
  const desk = document.querySelector('#desk');
  if (desk) {
    new MutationObserver(mount).observe(desk,{childList:true,subtree:true});
    mount();
  }
})();
