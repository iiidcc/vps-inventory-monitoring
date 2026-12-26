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
                    if (yes && item.buy) button(cell, '立即购买', 'success', '/go/' + id);
                    else if (no && Number(item.allow_sub ?? item.subscribable ?? 1)) button(cell, '补货通知', 'danger', '/user?product=' + id);
                    else button(cell, '暂无', 'muted');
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
