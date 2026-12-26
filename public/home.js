(() => {
    'use strict';
    const table = document.getElementById('table');
    const body = table.tBodies[0];
    const search = document.getElementById('search');
    const refresh = document.getElementById('refresh');
    const fields = [...table.tHead.rows[0].cells].map(th=>th.dataset.key);
    const vendors = JSON.parse(table.dataset.vendors || '{}');
    const filters = document.querySelector('.filters');
    const place = document.getElementById('placeFilter');
    const text = value => String(value ?? '').replace(/<[^>]*>/g, ' ').trim();
    const locations = item => [...new Set([text(item.place),text(item.route)].filter(Boolean))];
    const matchesVendor = item => !+table.dataset.vendor || Number(item.companyid ?? item.vendor_id) === +table.dataset.vendor;
    const tag = (item,k) => item[k] == null
        ? (k === 'hot' ? /badge-hot[^>]*>\s*热销/ : /badge-hot[^>]*>\s*推荐/).test(item.name)
        : !!Number(item[k]);
    let items = [];
    let loaded = false;

    // The server selects one mode, omitting all preview controls on the live site.
    const guest = guestDialog(document.getElementById('guestDialog'));
    function guestDialog(dialog) {
        if (!dialog || !dialog.showModal || !['preview','live'].includes(dialog.dataset.mode)) return null;
        const preview = dialog.dataset.mode === 'preview';
        const ids = key => dialog.querySelector('#g' + key);
        const labels = {
            email: ['邮箱地址',254,'请使用自己的邮箱。未收到验证码时，请检查垃圾邮件。',/^[^\s@]+@[^\s@]+\.[^\s@]+$/],
            telegram: ['Telegram 私聊 Chat ID',16,'请先向本站机器人发送 /start，再填写 5 至 16 位数字私聊 ID（首位非 0），不是用户名或机器人令牌。',/^[1-9][0-9]{4,15}$/],
            bark: ['Bark 设备 Key',128,'仅填写设备 Key（8 至 128 位字母、数字、下划线或连字符），不是完整 URL。',/^[A-Za-z0-9_-]{8,128}$/],
            serverchan: ['Server酱 SendKey',123,'仅支持 SCT 开头的 SendKey，其后为 10 至 120 位字母、数字、下划线或连字符。',/^SCT[A-Za-z0-9_-]{10,120}$/],
            pushplus: ['PushPlus Token',32,'填写个人推送 Token（32 位英文字母或数字），不要粘贴网址。',/^[A-Za-z0-9]{32}$/]
        };
        const form = ids('Form'), verify = ids('Verify'), done = ids('Done'), error = ids('Error');
        const title = ids('Title'), channel = ids('Channel'), target = ids('Target'), stock = ids('Stock');
        const price = ids('Price'), amount = ids('Amount'), code = ids('Code'), link = ids('Link');
        const go = ids('CancelSub'), copyHint = ids('CopyHint'), copyNote = copyHint.textContent;
        const sendButton = ids('Send'), submitButton = ids('Submit'), sendLabel = sendButton.textContent;
        let active = null, currentId = null, challenge = '';
        let expires = 0, retryAt = 0, ticker = 0;
        function tick() {
            if (preview) return;
            const now = Date.now();
            const wait = Math.max(0,Math.ceil((retryAt-now)/1000));
            sendButton.disabled = !!active || wait > 0;
            sendButton.textContent = wait ? wait+' 秒后可重发' : sendLabel;
            const left = Math.max(0,Math.ceil((expires-now)/1000));
            if (!verify.hidden) {
                submitButton.disabled = !!active || !challenge || !left;
                ids('Expiry').textContent = left ? '有效时间 '+Math.floor(left/60)+':'+String(left%60).padStart(2,'0')
                    + (wait?' · '+wait+' 秒后可重新申请':' · 未收到？请返回修改后重新申请。')
                    : '验证码已失效，请返回重新申请。';
            }
            if (!wait && !left) { clearInterval(ticker); ticker = 0; }
        }
        function syncClock() {
            if (preview) return;
            tick();
            if (!ticker && Math.max(retryAt,expires) > Date.now()) ticker = setInterval(tick,1000);
        }
        function stage(section, heading) {
            for (const part of [form, verify, done]) part.hidden = part !== section;
            ids('Notice').hidden = !preview && section !== form;
            error.textContent = '';
            title.textContent = heading;
            dialog.scrollTop = 0;
            if (dialog.open) title.focus({preventScroll:true});
        }
        function resetChallenge() {
            challenge = '';
            expires = 0;
            code.value = ids('Expiry').textContent = '';
            if (preview) ids('SampleCode').textContent = '';
            else ids('Sent').textContent = '';
        }
        function reset() {
            active?.abort();
            active = null;
            clearInterval(ticker); ticker = 0;
            dialog.removeAttribute('aria-busy');
            form.reset();
            verify.reset();
            for (const el of dialog.querySelectorAll('form input, form select, form button')) el.disabled = false;
            resetChallenge();
            currentId = null;
            link.value = target.value = error.textContent = ids('Result').textContent = '';
            if (preview) {
                ids('PreviewDetails').open = false;
                ids('PreviewText').textContent = '';
            }
            go.removeAttribute('href');
            copyHint.textContent = copyNote;
        }
        function syncChannel() {
            const [label,max,hint] = labels[channel.value];
            const option = channel.selectedOptions[0];
            target.value = '';
            target.type = !preview && !['email','telegram'].includes(channel.value) ? 'password' : 'text';
            target.placeholder = preview ? option.dataset.sample.replace('@n','12345678') : '填写'+label;
            target.inputMode = channel.value === 'email' ? 'email' : channel.value === 'telegram' ? 'numeric' : 'text';
            target.maxLength = max;
            ids('Label').textContent = label;
            ids('Hint').textContent = preview ? option.dataset.hint : hint;
            error.textContent = '';
        }
        function syncPrice() {
            ids('Extra').hidden = !price.checked;
            error.textContent = '';
        }
        function warn(message, el) {
            error.textContent = message;
            el?.focus();
        }
        async function send(path, payload, accept) {
            if (active) return;
            const lock = active = new AbortController();
            const controls = dialog.querySelectorAll('form input, form select, form button');
            const timer = setTimeout(() => lock.abort(), 15000);
            for (const el of controls) el.disabled = true;
            error.textContent = '';
            dialog.setAttribute('aria-busy','true');
            try {
                const res = await fetch('/api/guest/' + path, {
                    method:'POST', credentials:'same-origin', cache:'no-store', redirect:'error',
                    headers:{ Accept:'application/json', 'Content-Type':'application/json', 'X-CSRF-TOKEN': dialog.dataset.csrf },
                    body:JSON.stringify(payload), signal:lock.signal
                });
                const data = await res.json().catch(() => null);
                if (active !== lock || !dialog.open) return;
                if (!res.ok) {
                    if (res.status === 419) return warn('页面已过期，请刷新后重试。');
                    if (!preview) {
                        if (res.status === 410 && path === 'confirm') {
                            expires = 0;
                            challenge = code.value = '';
                            return;
                        }
                        const errors = {
                            403:'该订阅渠道暂不可用，请刷新页面确认。',
                            404:'此套餐暂不接受订阅。',
                            409:path === 'confirm'?'该渠道可能已订阅，或套餐已变更。请核对后再试。':'该渠道可能已订阅，请核对。',
                            422:path === 'confirm'?'验证码有误，请核对。':'请检查接收信息和提醒条件。',
                            429:'操作过于频繁，请稍后再试。'
                        };
                        return warn(errors[res.status] || '暂时无法处理订阅，请稍后重试。');
                    }
                    const msg = res.status >= 400 && res.status < 500 && data?.message;
                    return warn(msg || (res.status === 429 ? '操作过于频繁，请稍后重试。' : '暂时无法处理订阅，请稍后重试。'));
                }
                if (!data || !accept(data)) warn('无法读取订阅结果，请稍后重试。');
            } catch {
                if (active === lock && dialog.open) warn('请求未完成，请检查网络后再试。');
            } finally {
                clearTimeout(timer);
                if (active === lock) {
                    for (const el of controls) el.disabled = false;
                    active = null;
                    dialog.removeAttribute('aria-busy');
                    syncClock();
                }
            }
        }
        form.addEventListener('submit',e => {
            e.preventDefault();
            if (active || form.hidden || (!preview && retryAt > Date.now())) return;
            const value = target.value.trim();
            if (!labels[channel.value][3].test(value)) return warn('请检查' + ids('Label').textContent + '的格式。',target);
            if (!stock.checked && !price.checked) return warn('请至少选择一项提醒条件。',stock);
            const threshold = price.checked ? amount.value.trim() : '';
            if (threshold && (!/^\d{1,12}(?:\.\d{1,4})?$/.test(threshold) || +threshold <= 0)) return warn('价格上限请填写正数，最多四位小数。',amount);
            send('start',{
                product_id:currentId, channel:channel.value, target:value, restock:stock.checked,
                price_drop:price.checked, period:ids('Period').value, threshold
            },data => {
                if (!/^[a-f0-9]{32}$/i.test(data.challenge)) return false;
                if (preview) {
                    if (!/^[0-9]{6}$/.test(data.preview_code)) return false;
                    ids('SampleCode').textContent = data.preview_code;
                    ids('Expiry').textContent = '请在 ' + Math.ceil((Number(data.expires_in) || 300) / 60) + ' 分钟内填写。过期后请返回重新获取。';
                } else {
                    if ('preview_code' in data || data.preview || !Number.isInteger(data.expires_in) || data.expires_in <= 0) return false;
                    expires = Date.now()+data.expires_in*1000;
                    retryAt = Date.now()+120000;
                    ids('Sent').textContent = '已提交发送请求，请在 '+channel.selectedOptions[0].textContent+' 查收验证码，可能需要 1–2 分钟。';
                }
                challenge = data.challenge;
                target.value = '';
                stage(verify,'确认订阅');
                return true;
            });
        });
        verify.addEventListener('submit',e => {
            e.preventDefault();
            if (active || verify.hidden || !challenge || (!preview && expires <= Date.now())) return tick();
            if (!/^[0-9]{6}$/.test(code.value)) return warn('请输入 6 位数字。',code);
            send('confirm',{challenge,code:code.value},data => {
                if (!/^\/guest\/unsubscribe#[a-f0-9]{64}$/.test(data.unsubscribe)) return false;
                if (!preview && (data.preview || 'preview_code' in data || 'preview_text' in data)) return false;
                resetChallenge();
                go.href = link.value = location.origin + data.unsubscribe;
                ids('Result').textContent = (preview ? data.message || '操作完成' : '已订阅所选提醒。') + (data.mask ? ' · ' + data.mask : '');
                if (preview) {
                    ids('PreviewDetails').hidden = !data.preview_text;
                    ids('PreviewText').textContent = String(data.preview_text || '').replaceAll('{origin}', location.origin);
                }
                stage(done,'订阅成功');
                return true;
            });
        });
        price.addEventListener('change',syncPrice);
        channel.addEventListener('change',syncChannel);
        if (preview) ids('Sample').onclick = () => {
            // Fresh dummy values allow repeated previews without colliding with previous subscriptions.
            const demo = String(10000000 + crypto.getRandomValues(new Uint32Array(1))[0] % 90000000);
            target.value = channel.selectedOptions[0].dataset.sample.replace('@n',demo);
            error.textContent = '';
            target.focus();
        };
        if (preview) ids('Fill').onclick = () => { code.value = ids('SampleCode').textContent; error.textContent = ''; code.focus(); };
        ids('Back').onclick = () => { resetChallenge(); stage(form,'免注册订阅'); target.focus(); };
        ids('Copy').onclick = async () => {
            const url = link.value;
            if (!url) return;
            try {
                await navigator.clipboard.writeText(url);
                if (url === link.value) copyHint.textContent = '链接已复制，请勿分享给他人。';
            } catch {
                if (url !== link.value) return;
                link.focus(); link.select();
                copyHint.textContent = '已选中链接，请手动复制。';
            }
        };
        ids('Close').onclick = () => dialog.close();
        dialog.addEventListener('close', () => { if (!dialog.open) reset(); });
        window.addEventListener('pagehide', () => { if (dialog.open) dialog.close(); reset(); });
        return function trigger(cell,item,id,sold) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = sold ? 'btn danger' : 'guestPriceLink';
            btn.textContent = sold ? '补货通知' : '降价提醒';
            btn.setAttribute('aria-haspopup','dialog');
            btn.addEventListener('click',() => {
                reset();
                currentId = id;
                stock.checked = sold;
                price.checked = !sold;
                const currency = /^[A-Z]{3}$/.test(item.currency) ? '（' + item.currency + '）' : '';
                ids('AmountLabel').textContent = '价格上限' + currency;
                ids('Plan').textContent = text(item.name).replace(/\s+/g,' ') || '套餐 #' + id;
                ids('Login').href = '/user?product=' + id;
                syncChannel();
                syncPrice();
                stage(form,'免注册订阅');
                dialog.showModal();
                syncClock();
                title.focus({preventScroll:true});
            });
            cell.append(btn);
        };
    }

    // Some legacy names contain hot badges and line breaks. Some price strings
    // end midway through a closing tag. Never insert the stored HTML fragment.
    function format(cell, value) {
        let target = cell;
        for (const token of String(value ?? '-').replace(/<\/\s*$/, '').split(/(<[^<>]*>)/)) {
            if (!token) continue;
            if (/^<br\s*\/?>$/i.test(token)) {
                target.append(document.createElement('br'));
            } else if (/^<span\b/i.test(token)) {
                target = document.createElement('span');
                if (/\bbadge-hot\b/i.test(token)) target.classList.add('badge-hot');
                if (/color:\s*red\b/i.test(token)) target.classList.add('red');
                if (/font-weight:\s*bold\b/i.test(token)) target.classList.add('strong');
                if (/vertical-align:\s*middle\b/i.test(token)) target.classList.add('mid');
                cell.append(target);
            } else if (/^<\/span>$/i.test(token)) {
                target = cell;
            } else if (!/^<.*>$/s.test(token)) {
                target.append(token.replace(/&nbsp;/gi, '\u00a0').replace(/&amp;/gi, '&'));
            }
        }
    }

    function button(cell, label, color, path) {
        const element = document.createElement(path ? 'a' : 'span');
        element.className = 'btn ' + color;
        element.textContent = label;
        if (path) {
            element.href = path;
            element.target = '_blank';
            element.rel = 'noopener noreferrer';
        }
        cell.append(element);
    }

    function message(content) {
        body.replaceChildren();
        const cell = body.insertRow().insertCell();
        cell.colSpan = fields.length;
        cell.textContent = content;
    }

    function render() {
        if (!loaded) return;
        const term = search.value.trim().toLowerCase();
        const stock = document.getElementById('stockFilter')?.value;
        const badge = document.getElementById('tagFilter')?.value;
        const low = document.getElementById('minPrice')?.value;
        const high = document.getElementById('maxPrice')?.value;
        if (low && high && Number(low) > Number(high)) return message('最低价格不能高于最高价格');
        body.replaceChildren();
        for (const item of items) {
            const id = Number(item.id);
            if (!Number.isSafeInteger(id) || id < 1) continue;
            if (!matchesVendor(item)) continue;
            const marker = ({stale:'已过期', paused:'已暂停', unknown:'待核实', pending:'待检测'})[item.state];
            const yes = !marker && ['1', 1, true].includes(item.stock);
            const no = !marker && ['0', 0, false].includes(item.stock);
            if (no && table.dataset.soldout === '0') continue;
            if (stock && stock !== (yes ? 'yes' : no ? 'no' : 'other')) continue;
            if (badge && !tag(item,badge)) continue;
            if (place?.value && !locations(item).includes(place.value)) continue;
            if (low || high) {
                const price = Number(text(item.yearly).replace(/,/g, '').match(/\d+(?:\.\d+)?/)?.[0]);
                if (!Number.isFinite(price) || (low && price < +low) || (high && price > +high)) continue;
            }
            const row = body.insertRow();
            for (const field of fields) {
                const cell = row.insertCell();
                cell.dataset.key = field;
                if (field === 'ceping') {
                    if (item.ceping) button(cell, '评测or测速', 'info', '/ceping/' + id);
                    else button(cell, '暂无', 'info');
                } else if (field === 'stock') {
                    button(cell, yes ? '有货' : no ? '缺货' : marker || '待核实', yes ? 'success' : no ? 'danger' : 'muted');
                    if (item.last_success_at) {
                        cell.title = '最近成功检测：' + item.last_success_at;
                        if (table.dataset.time === '1') {
                            const time = document.createElement('time');
                            time.textContent = String(item.last_success_at);
                            cell.append(time);
                        }
                    }
                } else if (field === 'buy') {
                    const canSubscribe = Number(item.allow_sub ?? item.subscribable ?? 1);
                    if (yes && item.buy) button(cell, '立即购买', 'success', '/go/' + id);
                    if (guest && canSubscribe && Number(item.guest_sub ?? 1) && (yes || no)) guest(cell,item,id,no);
                    else if (no && canSubscribe) button(cell, '补货通知', 'danger', '/user?product=' + id);
                    else if (!(yes && item.buy)) button(cell, '暂无', 'muted');
                } else if (field === 'vendor') {
                    cell.textContent = vendors[item.companyid ?? item.vendor_id] || item.companyname || '—';
                } else {
                    format(cell, item[field]);
                }
            }
            for (const [key, text] of [['hot','热销'], ['featured','推荐']]) {
                if (item[key] == null) continue;
                const old = [...row.cells[0].querySelectorAll('.badge-hot')].find(b => b.textContent.trim() === text);
                if (!Number(item[key])) old?.remove();
                else if (!old) {
                    const badge = document.createElement('span');
                    badge.className = 'badge-hot';
                    badge.textContent = text;
                    row.cells[0].prepend(badge, ' ');
                }
            }
            if (term && ![...row.cells].some(cell => cell.textContent.toLowerCase().includes(term))) row.remove();
        }
        if (!body.rows.length) message('没有找到匹配的记录');
    }

    async function load() {
        refresh.disabled = true;
        try {
            const res = await fetch('/index/index/getlist.html', {
                credentials:'same-origin', cache:'no-store', headers:{ Accept:'application/json' },
                signal: globalThis.AbortSignal?.timeout?.(20000)
            });
            if (!res.ok) throw Error('request');
            const data = await res.json();
            items = Array.isArray(data) ? data : data.rows;
            if (!Array.isArray(items)) throw Error('format');
            if (place) {
                const previous = place.value;
                const names = [...new Set(items.filter(matchesVendor).flatMap(locations))].sort((a,b)=>a.localeCompare(b,'zh-CN'));
                place.replaceChildren(new Option('全部地区 / 机房',''),...names.map(n=>new Option(n,n)));
                if (names.includes(previous)) place.value = previous;
            }
            loaded = true;
            render();
        } catch {
            loaded = false;
            message('无法获取库存。请刷新重试或重新登录。');
        } finally {
            refresh.disabled = false;
        }
    }

    document.getElementById('coupon')?.addEventListener('click', async function () {
        let ok = false;
        try {
            await navigator.clipboard.writeText(this.value);
            ok = true;
        } catch {
            const t = document.createElement('textarea');
            t.value = this.value;
            document.body.append(t);
            t.select();
            try { ok = document.execCommand('copy'); } finally { t.remove(); }
        }
        this.textContent = this.value + (ok ? '(复制成功)' : '(请手动复制)');
        this.title = '再次点击重新复制优惠码';
    });
    search.addEventListener('input', render);
    filters?.addEventListener('input', render);
    document.getElementById('resetFilters')?.addEventListener('click',()=>{
        filters.querySelectorAll('select,input').forEach(el=>el.value='');
        search.value='';
        render();
    });
    refresh.addEventListener('click', load);
    load();
})();
