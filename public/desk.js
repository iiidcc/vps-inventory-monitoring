(() => {
'use strict';
const {msg,confirm,mount}=window.DeskUI;
const {name,csrf,role}=document.querySelector('#desk').dataset;
const asUser=location.pathname.replace(/\/$/,'')==='/user';
const admin=role==='admin'&&!asUser;
const options = {
    adapter:{bwh:'搬瓦工 · 订单页',whmcs:'WHMCS 订单页',html:'HTML 关键词',json:'JSON 字段 / API'},
    role:{user:'普通用户',admin:'管理员'}
};
const columnsMap={name:'套餐名称',cpu:'CPU',ram:'内存',disk:'硬盘',bandwidth:'带宽',flow:'月流量',route:'可选机房',yearly:'年付',ceping:'测速网站',stock:'库存状态',buy:'购买',vendor:'商家',place:'地区',monthly:'月付',frame:'架构',ip4:'IPv4',ip6:'IPv6',remark:'备注'};
const defaultColumns='name,cpu,ram,disk,bandwidth,flow,route,yearly,ceping,stock,buy';
const unapprovedUrl=s=>/(?:[a-z][a-z0-9+.-]*:\/\/|\/\/|(?:mailto|tel|data|javascript|ftp|file|tg):|(?:aff(?:iliate)?|ref|utm_\w+)=|www\.|(?:[a-z0-9-]+\.)+[a-z]{2,}\b|(?:\d{1,3}\.){3}\d{1,3}\b|\/(?:buy|go|ceping)\/)/iu.test(s);
const labels = {
    logo_path:'站点 Logo 路径',favicon_path:'网站图标路径',icp_number:'备案号',campaign_start:'活动开始时间',campaign_end:'活动结束时间',show_filters:'显示高级筛选',columns:'首页表格字段与顺序',
    go_seconds:'跳转等待秒数',go_title:'跳转页标题',go_note:'跳转说明',pushplus:'PushPlus',
    enabled:'启用',monitor:'检测库存',visible:'首页展示',notify:'补货提醒偏好',allow_sub:'允许订阅',hot:'热销标签',featured:'推荐标签',notices:'开启个人订阅提醒',
    show_coupon:'显示优惠码',show_announcement:'显示活动公告',show_links:'显示推荐及教程',show_soldout:'显示缺货套餐',show_vendors:'显示商家筛选',show_user:'显示用户中心入口',show_time:'显示上次检测时间',
    register_open:'开放用户注册',captcha_enabled:'启用算术验证码',monitor_enabled:'允许监控任务',allow_submit:'允许用户提交套餐',
    path:'目录数组路径',idField:'编号字段',nameField:'名称字段',vendor_id:'所属商家',name:'名称',pid:'产品编号 PID',slug:'网址别名 slug',sort:'排序权重',price_extra:'其他价格',vurl:'检测地址',buy:'购买地址 / AFF',ceping:'测评地址',rule_json:'检测规则 JSON',
    ram:'内存',disk:'硬盘',cpu:'CPU',ip4:'IPv4',ip6:'IPv6',frame:'架构',flow:'月流量',bandwidth:'带宽',route:'线路',place:'地区 / 机房',remark:'备注',currency:'币种',monthly:'月付',yearly:'年付',
    adapter:'检测方式',website:'商家官网',domains:'允许检测域名',interval_sec:'检测间隔（秒）',timeout_sec:'超时（秒）',retries:'重试次数',coupon:'优惠码',aff:'推广参数',description:'商家简介',
    password:'密码',current:'当前密码',again:'再次输入新密码',role:'账号角色',email:'邮箱',telegram:'Telegram ID',bark:'Bark',serverchan:'Server 酱',quiet:'免打扰时段',
    url:'商品地址',note:'补充说明',title:'首页大标题',announcement:'公告文案',coupon_url:'活动地址',discount:'优惠幅度',footer:'页脚版权',recommend_url:'推荐地址',tutorial_url:'教程地址',group_url:'交流群地址',
    group_label:'群入口文案',coupon_year:'优惠码年份',footer_link_1:'底部主站链接',footer_link_2:'中文网链接',footer_link_3:'官网中文版链接',seo_title:'标签页标题',seo_keywords:'SEO 关键词',seo_description:'页面描述',notification_template:'补货通知模板',channels:'渠道偏好'
};
const hints = {
    go_seconds:'请输入 1–10 的整数。',go_note:'仅用于站内购买过渡页面，不改变推广地址。',icp_number:'填写后链接至工信部备案查询。',campaign_start:'北京时间，从该分钟起生效，留空不限。',campaign_end:'北京时间，到该分钟即结束，留空不限。',logo_path:'仅同站 /static/ 下的 PNG、JPG、JPEG、WEBP、GIF 或 ICO 文件。',favicon_path:'仅同站 /static/ 下的图片路径，留空使用默认。',show_filters:'状态、地区、年付范围和标签筛选。',
    aff:'例：aff=123&ref=abc。搬瓦工需包含数字 aff。只在手动生成时使用，不覆盖已保存的套餐链接。',path:'根节点是数组时留空。多层结构使用点路径，例如 data.products。',rule_json:'搬瓦工和 WHMCS 留空；网页：{"in":"可购买","out":"已售罄"}；JSON：{"path":"data.stock","in":true,"out":false}。',
    announcement:'支持 {coupon}、{discount} 和 {vendor} 占位符。',discount:'例如 6.77%',domains:'多个域名用英文逗号分隔，不填协议或路径。',slug:'小写字母、数字及短横线。',vurl:'仅用于库存检测，使用 HTTPS；不要填写推广跳转地址。',buy:'保留完整推广参数，监控不会访问此链接。',
    quiet:'例如 22:00-08:00',interval_sec:'60–86400 秒',timeout_sec:'2–20 秒',retries:'0–2 次',notify:'实际发送取决于全局开关和接收偏好。',channels:'实际发送仍受全局开关、商家及套餐设置限制。',notification_template:'{购买链接}、{推广链接}、{go} 或 {buy} 统一为一条站内购买链接，自动追加到末尾；请勿填写网址。'
};
const group = (title,keys) => ({title,keys:keys.split(' ')});
// Minutes, shared by the readout, editor and validation. The server chooses
// the effective tier and due time; the browser never reclassifies a product.
const tierGroups=[
    {title:'库存检测',min:1,max:1440,slots:[
        ['tier_hot_min','热门缺货',2,'标记为热销的缺货套餐'],
        ['tier_sub_min','订阅缺货',5,'有用户订阅的缺货套餐'],
        ['tier_sold_min','普通缺货及未知',10,'常规缺货或库存待核实'],
        ['tier_available_min','有货',30,'已确认可购买的套餐']
    ]},
    {title:'商家目录',min:60,max:10080,slots:[
        ['tier_discovery_min','新套餐发现',1440,'仅检查已开启随调度检查的目录，不自动上架'],
        ['tier_sync_min','配置与价格核对',1440,'核对商家公开数据，保留手动填写的内容']
    ]}
];
const forms={
    product:[group('套餐信息','name vendor_id pid sort place route remark'),group('链接与规则','vurl buy ceping rule_json'),group('配置与价格','cpu ram disk frame ip4 ip6 flow bandwidth monthly yearly currency price_extra'),group('展示与监控','enabled visible monitor allow_sub notify hot featured')],
    discover:[group('公开 JSON 目录','url path idField nameField')],
    vendor:[group('商家信息','name slug website description coupon aff sort'),group('检测策略','adapter interval_sec timeout_sec retries domains rule_json'),group('商家开关','enabled visible monitor notify')],
    user:[group('账号权限','name role password enabled')],
    profile:[group('接收设置','notices quiet'),group('接收方式','email telegram bark serverchan pushplus')],
    password:[group('修改登录密码','current password again')],
    submit:[group('提交新套餐','name url note')],
    bulk:[group('仅修改勾选的字段','vendor_id sort rule_json enabled visible monitor allow_sub notify hot featured')],
    settings:[group('首页信息','title footer announcement coupon_url coupon discount coupon_year note'),group('品牌与活动','logo_path favicon_path icp_number campaign_start campaign_end'),group('购买跳转页','go_title go_seconds go_note'),group('推荐与社交','recommend_url tutorial_url group_label group_url'),group('页脚链接','footer_link_1 footer_link_2 footer_link_3'),group('显示开关','show_coupon show_announcement show_links show_soldout show_vendors show_user show_time show_filters'),group('表格列','columns'),group('搜索引擎','seo_title seo_keywords seo_description')],
    schedule:[group('库存检测','monitor_enabled')],
    system:[group('订阅与提交','allow_sub allow_submit'),group('账号与登录','register_open captcha_enabled')]
};
const flags=new Set('enabled monitor visible notify allow_sub hot featured notices show_coupon show_announcement show_links show_soldout show_vendors show_user show_time show_filters monitor_enabled allow_submit register_open captcha_enabled'.split(' '));
const long=new Set('go_note columns vurl buy ceping rule_json domains announcement coupon_url footer website description url note seo_description recommend_url tutorial_url group_url footer_link_1 footer_link_2 footer_link_3 notification_template channels remark'.split(' '));
const textArea=new Set('go_note rule_json description announcement note seo_description notification_template remark'.split(' '));
const numbers=new Set('go_seconds sort interval_sec timeout_sec retries'.split(' '));
const pages=admin?[
    ['工作台',['overview','总览','DataBoard'],['runs','监控运行看板','TrendCharts'],['schedule','定时任务','Clock'],['checks','检测记录','Monitor'],['events','库存变化','TrendCharts'],['history','补货日历','Calendar'],['prices','价格历史','PriceTag']],
    ['资源管理',['products','套餐管理','Box'],['discovery','发现套餐','Search'],['vendors','商家管理','Shop'],['statistics','推广统计','DataAnalysis'],['trash','回收站','Delete']],
    ['用户与内容',['users','用户管理','User'],['guests','游客订阅','Message'],['submissions','提交审核','DocumentChecked'],['settings','首页管理','House'],['channels','通知中心','Bell'],['alerts','投递记录','Message']],
    ['系统',['system','系统设置','Setting'],['audit','操作日志','Clock'],['password','账号安全','Key']]
]:[
    ['个人中心',['overview','我的概览','DataBoard'],['products','浏览套餐','Box'],['favorites','我的收藏','Star'],['submissions','我的提交','DocumentChecked']],
    ['订阅与提醒',['subscriptions','我的订阅','Bell'],['preferences','订阅偏好','Operation'],['profile','通知偏好','Setting'],['messages','消息中心','Message']],
    ['套餐动态',['events','库存变化','TrendCharts'],['history','补货日历','Calendar'],['prices','价格历史','PriceTag']],
    ['账号安全',['password','修改密码','Key'],['sessions','登录与设备','Monitor'],['recover','密码恢复','Lock']]
];
const pageMap=Object.fromEntries(pages.flatMap(([g,...ps])=>ps.map(([key,title,icon])=>[key,{g,title,icon}])));
const labelsForAction={discover:'目录设置',vendor:'商家',product:'套餐',user:'用户',submit:'新套餐',bulk:'批量编辑',import:'导入套餐',detail:'套餐详情'};
const blank=()=>({discovery:[],products:[],vendors:[],users:[],checks:[],events:[],favorites:[],subscriptions:[],submissions:[],settings:{},health:{},profile:{},messages:[],audit:[],alerts:[],prices:[]});
const txt=v=>String(v??'').replace(/<[^>]*>/g,' ').replace(/<\/\s*$/,'').replace(/&nbsp;|&#160;/gi,' ').replace(/&amp;/g,'&').replace(/&quot;/g,'"').replace(/\s+/g,' ').trim();
const idFromQuery=Number(new URLSearchParams(location.search).get('product'));
const dayOffset=(date,n)=>new Date(Date.parse(date+'T00:00:00Z')+n*86400000).toISOString().slice(0,10);
const csvColumns=forms.product.flatMap(g=>g.keys);
const csvProtect=x=>/^[\s]*[=+@\-\t\r]/.test(x)?"'"+x:x;
function parseCsv(raw) {
 const rows=[];let line=[],str='',quote=false;
 for(let i=0;i<raw.length;i++){
    const c=raw[i];
    if(c==='"'){ if(quote&&raw[i+1]==='"'){str+='"';i++}else quote=!quote }
    else if(!quote&&(c===','||c==='\n'||c==='\r')){line.push(str);str='';if(c!==','){if(line.some(v=>v.trim()))rows.push(line);line=[]}}
    else str+=c;
 }
 if(quote) throw Error('CSV 双引号没有闭合');
 line.push(str);if(line.some(x=>x.trim()))rows.push(line);
 const cols=rows.shift()?.map(s=>s.trim())||[];
 if(!['name','vendor_id','vurl','buy'].every(x=>cols.includes(x))||cols.some(x=>!csvColumns.includes(x))||new Set(cols).size!==cols.length)throw Error('请使用导出的 CSV 作为模板，保留英文表头。');
 return rows.map((row,i)=>{
   if(row.length!==cols.length)throw Error('第 '+(i+2)+' 行列数不匹配。');
   return Object.fromEntries(cols.map((key,j)=>[key,row[j].replace(/^'(?=\s*[=+@\-\t\r])/,'')]));
 });
}
const clone=x=>JSON.parse(JSON.stringify(x));
const hash=()=>Object.hasOwn(pageMap,location.hash.slice(1))?location.hash.slice(1):'overview';
const guestChannels={email:'电子邮件',telegram:'Telegram',bark:'Bark',serverchan:'Server酱',pushplus:'PushPlus'};
const guestStatuses={active:'订阅中',paused:'已暂停',cancelled:'已退订'};
const guestBlank=()=>({
    data:null,at:'',draft:{enabled:false,channels:[]},input:'',query:{q:'',status:'',channel:'',page:1},
    selected:[],loading:false,saving:false,error:'',abort:null
});
mount({
 data:()=>({
    guest:guestBlank(),guestChannels,guestStatuses,
    ruleId:0,deviceLog:null,deviceAbort:null,recoveryCode:'',
    admin,name,role,passwordMin:8,columnsMap,options,labels,hints,forms,flags,long,textArea,numbers,pages,pageMap,labelsForAction,tierGroups,
    runData:null,runLoading:false,runAbort:null,runTimer:null,runPick:null,runMetric:'elapsed_ms',runError:'',
    findShop:'',findStatus:'all',findSelection:[],isCopy:false,autoNote:'',autoValues:{},
    discoveries:null,catalogMessage:'',catalogChecked:'',catalogSaved:false,discoveryEnabled:0,historyId:'',historyMonth:'',historyDay:'',historyRange:30,
    inboxView:"all",currentPage:1,perPage:20,risk:null,ack:'',
    db:blank(),page:hash(),drawer:false,mobile:false,dark:false,loading:false,ready:false,busy:false,error:'',err:'',q:'',vendor:'',state:'',selected:[],kind:'',draft:{},chosen:[],imports:[],inline:{},dirty:false,last:'',sample:null
 }),
 computed:{
    noticePage(){return this.owner&&['channels','alerts'].includes(this.page)},
    unread(){return this.db.messages.filter(m=>m.state==='unread').length},
    inboxItems(){
        const q=this.q.toLowerCase().trim();
        return this.db.messages.filter(m=>(this.inboxView==='all'?m.state!=='archived':m.state===this.inboxView)&&
            (!q||[m.title,m.summary,this.channelNames[m.channel],this.deliveryStates[m.status]].join(' ').toLowerCase().includes(q)));
    },
    onGuests(){return this.page==='guests'&&this.canVisit('guests')},
    guestChanged(){
        const {data,draft}=this.guest;
        return !!data&&(draft.enabled!==data.enabled||Object.keys(guestChannels).some(k=>draft.channels.includes(k)!==data.channels.includes(k)));
    },
    guestReadyChannels(){
        const d=this.guest.data;
        if(!d||d.site_enabled===false)return [];
        if(d.preview)return Object.keys(guestChannels);
        return d.alerts_enabled&&Array.isArray(d.available)?d.available:[];
    },
    guestActive(){
        const d=this.guest.data;
        return !!d?.enabled&&d.channels.some(k=>this.guestReadyChannels.includes(k));
    },
    guestBlock(){
        const {data,draft}=this.guest;
        if(!data)return '';
        if(data.site_enabled===false)return '全站订阅已关闭。请先在「系统设置」中开启「允许订阅」。';
        if(!data.preview&&!data.alerts_enabled)return '全局投递已关闭。开启投递前，首页不会显示游客订阅入口。';
        if(!data.preview&&data.monitor_enabled===false)return '监控已暂停，恢复监控后才能接受新订阅。';
        if(!data.preview&&data.worker_ready===false)return '未检测到近五分钟内可用的投递任务，请检查静默校准和 stock:deliver。';
        if(!this.guestReadyChannels.length)return '暂无可用渠道。请检查「通知中心」的渠道配置和投递服务。';
        if(!draft.enabled)return '';
        if(!draft.channels.length)return '启用免注册订阅至少需要一个渠道。';
        if(!draft.channels.some(k=>this.guestReadyChannels.includes(k)))return '请至少开启一个标为「可用」的渠道。';
        return '';
    },
    guestRows(){return this.guest.data?.items||[]},
    guestPages(){return Math.max(1,Math.ceil((this.guest.data?.total||0)/(this.guest.data?.per_page||20)))},
    guestPicked(){
        const ids=new Set(this.guest.selected);
        return this.guestRows.filter(r=>ids.has(r.id));
    },
    guestCanPause(){return this.guestPicked.filter(r=>r.status==='active')},
    guestCanResume(){return this.guestPicked.filter(r=>r.status==='paused')},
    guestPending(){return this.guest.loading||this.guest.saving},
    onRuns(){return this.ready&&admin&&this.page==='runs'&&this.canVisit('runs')},
    runRows(){return this.runData?.runs||[]},
    runCurrent(){return this.runRows.find(r=>r.id===this.runPick)||this.runRows[0]||null},
    runLive(){return this.runRows.some(r=>r.status==='running')},
    runQueue(){return this.runData?.backlog||{}},
    runBars(){
        const rows=this.runRows.slice(0,12).reverse();
        const max=Math.max(1,...rows.map(r=>+r[this.runMetric]||0));
        return rows.map(r=>({r,h:Math.max(0,+r[this.runMetric]||0)*100/max,
            label:this.runMetric==='elapsed_ms'?this.runDuration(r.elapsed_ms):this.runCount(r.requests)}));
    },
    runMetrics(){
        const r=this.runCurrent,q=this.runQueue;
        if(!r)return [];
        const saving=Number(r.saved), signed=saving<0;
        return [
            ['Clock',r.status==='running'?'已运行':'本轮耗时',this.runDuration(r.elapsed_ms),'已检 '+r.checked+' / '+r.expected+' · 跳过 '+r.skipped,'brand'],
            ['Monitor','HTTP 请求',this.runCount(r.requests),'目录 '+r.catalog_requests+' · 检测页 '+r.cart_requests,'brand'],
            ['TrendCharts',signed?'预计净增加':'预计净节省',r.saved==null?'—':this.runCount(Math.abs(saving)),'免查 '+r.screened+' 个套餐 · 目录 '+r.catalog_requests+' 次',signed?'warn':'mint'],
            ['DocumentChecked','实时待检测',this.runCount(q.due),'超时 60 秒以上 '+q.overdue+' · 监控 '+q.enabled,q.overdue?'warn':'mint']
        ];
    },
    preview(){return this.db.health.preview!==false&&this.db.health.preview!==0},
    delivery(){return !this.preview&&(this.db.health.delivery===true||+this.db.health.delivery===1)},
    findVendor(){return this.byVendor[this.findShop]||this.db.vendors[0]||null},
    findFeed(){return (this.db.discovery||[]).find(s=>+s.vendor_id===+this.findVendor?.id)},
    findItems(){
        const seen=new Map(this.db.products.filter(p=>+p.vendor_id===+this.findVendor?.id).map(p=>[String(p.pid),p]));
        return (this.findFeed?.items||[]).map(i=>{
            const pid=String(i.pid),exists=seen.get(pid);
            return {...i,pid,known:!!exists||!!+i.known,archived:!!+i.archived,ready:!!+i.ready,draft:i.draft||{}}
        }).sort((a,b)=>Number(a.known)-Number(b.known)||Number(b.ready)-Number(a.ready)||a.pid.localeCompare(b.pid,'zh-CN',{numeric:true}));
    },
    findRows(){return this.findItems.filter(i=>(
       this.findStatus==='all'||(this.findStatus==='new'&&!i.known)||(this.findStatus==='known'&&i.known)||(this.findStatus==='other'&&!i.known&&!i.ready)
    )&&this.found(i.name,i.pid,i.draft.route,i.draft.place,i.draft.ram,i.draft.cpu,i.draft.disk,i.draft.frame,i.draft.bandwidth))},
    findAllowed(){return this.findRows.filter(i=>!i.known&&i.ready).map(i=>i.pid)},
    findPicked(){const set=new Set(this.findSelection);return this.findAllowed.filter(id=>set.has(id))},
    findNew(){return this.findItems.filter(i=>!i.known).length},
    findAll(){return this.findAllowed.length>0&&this.findPicked.length===this.findAllowed.length},
    newProduct(){return this.drawer&&this.kind==='product'&&!this.draft.id&&this.can('monitor')&&this.can('catalog')&&!this.isCopy},
    matches(){
        if(!this.newProduct)return [];
        return (this.db.discovery?.find(f=>+f.vendor_id===+this.draft.vendor_id)?.items||[]).filter(i=>!+i.known)
    },
    historyProducts(){return admin?this.db.products:this.list.filter(p=>this.subscribed.has(+p.id))},
    scopedEvents(){return admin?this.db.events:this.db.events.filter(e=>this.subscribed.has(+e.product_id)&&this.byId[e.product_id])},
    today(){return this.db.history?.today||new Date(Date.now()+28800000).toISOString().slice(0,10)},
    historyMap(){
        const byDay=new Map();
        const insert=(date,id,restock,sold,log)=>{
            id=+id;
            if(!id||!/^\d{4}-\d{2}-\d{2}$/.test(date)||date>this.today||(this.historyId&&+this.historyId!==id)||(!admin&&(!this.subscribed.has(id)||!this.byId[id])))return;
            if(!byDay.has(date))byDay.set(date,new Map());
            const day=byDay.get(date);
            if(!day.has(id))day.set(id,{id,restock:0,sold:0,logs:[],summary:false});
            const record=day.get(id);
            if(log)record.logs.push(log);
            if(!log||!record.summary){record.restock+=restock;record.sold+=sold}
            if(!log)record.summary=true;
        };
        for(const r of this.db.history?.days||[]){
            const up=Math.max(0,Number(r.restocks)||0),down=Math.max(0,Number(r.soldouts)||0);
            if(up||down)insert(String(r.day).slice(0,10),r.product_id,up,down,null);
        }
        for(const e of this.scopedEvents){
            if(e.old_stock==null||e.stock==null||+e.old_stock===+e.stock)continue;
            insert(String(e.created_at).slice(0,10),e.product_id,+e.stock===1?1:0,+e.stock===0?1:0,e);
        }
        return byDay;
    },
    historyStart(){return dayOffset(this.today,-89)},
    historyMonths(){
        const keys=new Set(Array.from({length:90},(_,n)=>dayOffset(this.today,-n).slice(0,7)));
        this.historyMap.forEach((_,date)=>keys.add(date.slice(0,7)));
        return [...keys].sort().reverse();
    },
    monthKey(){
        if(this.historyMonths.includes(this.historyMonth))return this.historyMonth;
        return [...this.historyMap.keys()].sort().at(-1)?.slice(0,7)||this.today.slice(0,7);
    },
    monthGrid(){
        const first=this.monthKey+'-01',offset=(new Date(first+'T00:00:00Z').getUTCDay()+6)%7;
        const items=[];
        for(let n=0;n<31;n++){
            const date=dayOffset(first,n);
            if(!date.startsWith(this.monthKey))break;
            items.push(this.historyEntry(date));
        }
        return {items,offset};
    },
    selectedDay(){
        if(this.historyDay.startsWith(this.monthKey))return this.historyDay;
        const list=this.monthGrid.items.filter(it=>it.valid);
        return (list.filter(it=>it.records.length).at(-1)||list.at(-1))?.date||this.today;
    },
    selectedRecords(){return this.historyEntry(this.selectedDay).records},
    trend(){
        const items=Array.from({length:this.historyRange},(_,i)=>this.historyEntry(dayOffset(this.today,i-this.historyRange+1)));
        return {items,restock:items.reduce((s,it)=>s+it.restock,0),sold:items.reduce((s,it)=>s+it.sold,0),max:Math.max(...items.map(it=>it.restock+it.sold))};
    },

    owner(){return admin&&this.ready&&(this.db.owner===true||+this.db.owner===1||(this.db.owner==null&&this.db.caps==null))},
    menu(){
        return pages.map(([title,...links])=>[title,...links.filter(([key])=>this.canVisit(key))]).filter(group=>group.length>1);
    },
    meta(){return pageMap[this.page]},
    list(){return this.db.products.filter(p=>!p.deleted_at)},
    removed(){return this.db.products.filter(p=>p.deleted_at)},
    channelNames(){return {tg:'Telegram 私聊',ft:'Server 酱',tg_channel:'Telegram 频道',email:'电子邮件',bark:'Bark',pushplus:'PushPlus',wecom:'企业微信',dingtalk:'钉钉',feishu:'飞书',webhook:'Webhook'}},
    deliveryStates(){return {claimed:'处理中 / 待核对',pending:'待处理',sending:'发送中',sent:'已发送',failed:'发送失败',unknown:'待核对',uncertain:'结果未知',retry:'待重试',cancelled:'已取消',expired:'已过期'}},
    byId(){return Object.fromEntries(this.db.products.map(p=>[p.id,p]))},
    byVendor(){return Object.fromEntries(this.db.vendors.map(v=>[v.id,v]))},
    subscribed(){return new Set(this.db.subscriptions.map(Number))},
    ruleItems(){return this.historyProducts.filter(p=>this.found(p.name,p.pid,p.id,this.byVendor[p.vendor_id]?.name))},
    ruleProduct(){return this.subscribed.has(this.ruleId)?this.byId[this.ruleId]:null},
    ruleNote(){
        if(!+this.db.profile.notices)return '个人订阅提醒已关闭，保存规则不会自动开启。';
        if(!this.delivery)return '当前不发送外部通知，仍可保存套餐偏好。';
        const {channels,enabled}=this.db.preferences;
        const selected=this.inline.channels.length?this.inline.channels:Object.keys(channels);
        if(!selected.some(k=>this.db.profile[channels[k]]))return '请先在通知偏好中填写所选渠道的接收信息。';
        if(!selected.some(k=>this.db.profile[channels[k]]&&enabled.includes(k)))return '所选且已绑定的渠道暂未开放。';
        if(!+this.ruleProduct.notify||!+this.byVendor[this.ruleProduct.vendor_id]?.notify)return '商家或套餐暂未开放提醒。';
        return '实际发送还受站点投递设置和免打扰时段限制。';
    },
    onSessions(){return this.ready&&!admin&&this.page==='sessions'},
    faved(){return new Set(this.db.favorites.map(Number))},
    unlisted(){
        if(admin||!['favorites','subscriptions'].includes(this.page))return [];
        return this.db[this.page].filter(id=>!this.byId[id]);
    },
    productPage(){return ['products','subscriptions','favorites','trash','statistics'].includes(this.page)},
    inlinePage(){return ['settings','system','schedule','profile','password'].includes(this.page)},
    rows(){
        let list=this.page==='trash'?this.removed:this.list;
        if(this.page==='subscriptions')list=list.filter(p=>this.subscribed.has(+p.id));
        if(this.page==='favorites')list=list.filter(p=>this.faved.has(+p.id));
        if(this.page==='statistics')list=[...list].sort((a,b)=>Number(b.clicks||0)-Number(a.clicks||0));
        return list.filter(p=>(!this.vendor||p.vendor_id==this.vendor)&&(!this.state||this.status(p).key===this.state)&&this.found(p.name,p.pid,p.id,p.place,p.route,this.byVendor[p.vendor_id]?.name));
    },
    logs(){
       const list=(this.page==='events'?this.scopedEvents:this.db[this.page])||[];
       return list.filter(r=>this.found(r.name,r.note,r.url,r.role,r.channel,r.status,r.monthly,r.yearly,r.id,r.action,r.detail,r.actor,r.slug,r.reason,r.domains,r.created_at,this.byId[r.product_id]?.name,this.byId[r.product_id]?.pid));
    },
    selectable(){
        if(this.page==='products')return this.can('catalog');
        if(this.page==='trash')return this.can('catalog')||this.can('purge');
        return this.owner&&['users','vendors','submissions'].includes(this.page);
    },
    filtered(){return this.productPage?this.rows:this.logs},
    maxPage(){return Math.max(1,Math.ceil(this.filtered.length/this.perPage))},
    pageIndex(){return Math.max(1,Math.min(this.currentPage,this.maxPage))},
    sliceStart(){return (this.pageIndex-1)*this.perPage},
    currentRows(){return this.filtered.slice(this.sliceStart,this.sliceStart+this.perPage)},
    eligible(){return this.filtered.filter(r=>this.selectable&&!this.blockedReason(r))},
    eligibleIds(){return this.eligible.map(r=>+r.id)},
    pageIds(){return this.currentRows.filter(r=>this.selectable&&!this.blockedReason(r)).map(r=>+r.id)},
    picked(){return new Set(this.selected)},
    marked(){return this.pageIds.filter(id=>this.picked.has(id)).length},
    allPage(){return this.pageIds.length>0&&this.marked===this.pageIds.length},
    allFiltered(){return this.eligibleIds.length>0&&this.eligibleIds.every(id=>this.picked.has(id))},
    entity(){return ({vendors:'商家',users:'用户',submissions:'申请',trash:'回收站套餐'})[this.page]||'套餐'},
    extraDelete(){return ({vendors:'delete_vendors',users:'delete_users',submissions:'delete_submissions'})[this.page]},
    confirmText(){return this.risk?'永久删除 '+this.risk.ids.length+' 条':''},
    jumpUrl(){return this.list.length?location.origin+'/go/'+Number(this.list[0].id):''},
    previewProblem(){
        if(this.page!=='channels')return '';
        const source=String(this.inline.notification_template||'');
        if(/\{(?:测评链接|ceping)\}/iu.test(source))return '测评链接已停用，请改用 {购买链接}。';
        if(unapprovedUrl(source))return '请删除网址，仅使用 {购买链接} 等站内跳转占位符。';
        return '';
    },

    homeColumns(){
        const ids=String(this.inline.columns||defaultColumns).split(',').map(x=>x.trim()).filter(x=>Object.hasOwn(columnsMap,x));
        return [...new Set(['name',...ids])];
    },
    stats(){
       const list=admin?this.list:this.list.filter(p=>this.subscribed.has(+p.id));
       const yes=list.filter(p=>this.status(p).key==='yes').length,no=list.filter(p=>this.status(p).key==='no').length;
       return {total:list.length,yes,no,other:list.length-yes-no};
    },
    cards(){
       const s=this.stats;
       return admin?[['全部套餐',s.total,'Box','products',''],['确认有货',s.yes,'CircleCheck','products','yes'],['确认缺货',s.no,'Clock','products','no'],['待核实 / 暂停',s.other,'Warning','products','other']]:
       [['已订阅',s.total,'Bell','subscriptions',''],['订阅中有货',s.yes,'CircleCheck','subscriptions','yes'],['订阅中缺货',s.no,'Clock','subscriptions','no'],['已收藏',this.faved.size,'Star','favorites','']];
    },
    dist(){const s=this.stats,n=s.total||1;return {background:s.total?'conic-gradient(var(--mint) 0 '+s.yes/n*100+'%, var(--blue) 0 '+(s.yes+s.no)/n*100+'%, var(--gold) 0)':'var(--line)'}},
    recent(){return (admin?this.db.checks:this.scopedEvents).slice(0,7)},
    recentStats(){
       const rows=this.db.checks;
       const coverage=new Set(rows.map(r=>+r.product_id)).size;
       const validated=rows.filter(r=>r.stock!=null).length;
       const ms=rows.map(r=>Number(r.duration_ms)).filter(d=>d>=0);
       return [['记录总数',rows.length],['覆盖套餐',coverage],['有效判定',validated],['平均耗时',ms.length?Math.round(ms.reduce((a,b)=>a+b,0)/ms.length)+' ms':'—']];
    },
    eventStats(){
       const rows=this.scopedEvents,restocks=rows.filter(e=>e.old_stock!=null&&+e.old_stock===0&&+e.stock===1),sold=rows.filter(e=>+e.old_stock===1&&e.stock!=null&&+e.stock===0);
       return [['已载入变化',rows.length],['补货记录',restocks.length],['售罄记录',sold.length],['涉及套餐',new Set(rows.map(e=>e.product_id)).size]];
    },
    recordPreview(){
        if(this.page!=='channels'||this.previewProblem)return '';
        const p=this.list[0];if(!p)return '';
        const v=this.byVendor[p.vendor_id]||{};
        const initial=String(this.inline.notification_template||'').trim()||'您关注的{name}有货啦！';
        const names={vendor:'商家名称',name:'套餐名称',pid:'产品编号',place:'机房位置',cpu:'CPU',ram:'内存',disk:'硬盘',flow:'流量',bandwidth:'带宽',monthly:'月付价格',yearly:'年付价格',coupon:'优惠码',time:'检测时间',price:'当前价格',old_price:'原价格',period:'周期',currency:'币种'};
        const fields={...p,vendor:v.name,coupon:v.coupon,time:this.date(p.checked_at)},values=Object.create(null);
        for(const [k,alias] of Object.entries(names))values[k]=values[alias]=txt(fields[k]);
        const text=initial.replace(/(?:购买地址|测评地址|购买链接|测评链接|推广链接|购买)?[ :：]*\{(?:buy|go|ceping|推广链接|购买链接|测评链接)\}/gu,'')
            .split('\n').map(txt).join('\n').replace(/\{([^{}]+)\}/g,(x,k)=>Object.hasOwn(values,k)?values[k]:x)
            .replace(/[。．｡]/gu,'.').replace(/：/gu,':').replace(/[／＼]/gu,'/')
            .replace(/(?:[a-z][a-z0-9+.-]*:\/\/|(?:http|https|mailto|tg|ftp|file|javascript|tel):|www\.|\/\/|(?:aff(?:iliate)?|ref|utm_\w+)=)[^\s]*/giu,' ')
            .replace(/(?:[\p{L}\p{N}_-]+\.)+[\p{L}][\p{L}\p{N}-]*(?:\/[^\s]*)?|\b\d{1,3}(?:\.\d{1,3}){3}\b/gu,' ')
            .replace(/(?<![0-9])\.|\.(?![0-9])|(?<![0-9]):|:(?![0-9])/gu,' ')
            .replace(/[^\p{L}\p{N}\p{M} .:\n,!，！？、；（）【】+$¥€£%#_-]/gu,' ')
            .replace(/\d+(?:\.\d+){2,}/g,' ').replace(/ +/g,' ').replace(/ *\n(?: *\n)* */g,'\n').trim();
        const safe=new TextDecoder().decode(new TextEncoder().encode(text).subarray(0,1600)).replace(/\uFFFD$/,'').trim();
        return (safe||'套餐状态更新')+'\n购买：'+this.jumpUrl;
    },

    scene(){return this.drawer?this.kind:this.page},
    editing(){return this.drawer?this.draft:this.inline},
    fieldGroups(){return forms[this.scene]||[]},
    drawerTitle(){return ['bulk','detail','import','submit','discover'].includes(this.kind)?labelsForAction[this.kind]:(this.draft.id?'编辑':'新增')+labelsForAction[this.kind]},
    metrics(){let h=this.db.health;return [['PHP',h.php],['数据库',h.db],['最近检测',h.last],['检测记录',h.checks],['库存事件',h.events],['通知投递',this.delivery?'已启用':'投递关闭']]}
 },
 watch:{
    onSessions(show){
        if(show)this.readSessions();
        else{this.deviceAbort?.abort();this.deviceAbort=null;this.deviceLog=null}
    },
    onGuests(show){
        if(show)this.fetchGuests();
        else{this.guest.abort?.abort();this.guest=guestBlank()}
    },
    guestChanged(changed){if(this.onGuests)this.dirty=changed},
    onRuns(show){
        if(show)this.fetchRuns();
        else{this.runStop();this.runPick=null;this.runData=null;this.runError=''}
    },
    findShop(){this.resetSelection();this.q='';this.findStatus='all';this.err=''},findStatus:'resetSelection',q:'resetSelection',state:'resetSelection',vendor:'resetSelection'},
 beforeUnmount(){this.guest.abort?.abort();this.deviceAbort?.abort();this.runStop();document.removeEventListener('visibilitychange',this.runVisibility)},
 mounted(){
    document.addEventListener('notice-center-dirty',e=>{if(this.noticePage)this.dirty=!!e.detail});
    document.addEventListener('notice-center-saved',()=>{if(this.noticePage&&!this.dirty)this.reload()});
    document.addEventListener('visibilitychange',this.runVisibility);
    try{this.dark=localStorage.getItem('deskTheme')==='night'}catch{}
    this.syncTheme();
    window.addEventListener('hashchange',async()=>{
        if(!admin&&['profile','preferences','recover'].includes(this.page)&&!await this.allowLeave()){
            history.replaceState(null,'','#'+this.page);return;
        }
        this.route();
    });
    window.addEventListener('pagehide',()=>{this.recoveryCode=''});
    window.addEventListener('beforeunload',e=>{if(this.dirty){e.preventDefault();e.returnValue=''}});
    this.reload().then(ok=>{if(ok&&!location.hash&&idFromQuery&&this.byId[idFromQuery]&&!admin)this.open('detail',this.byId[idFromQuery])});
 },
 methods:{
    ruleDraft(id){
        const r=this.db.preferences?.rules[id]||{};
        return {restock:+(r.restock??1),price_drop:+(r.price_drop??0),period:r.period||'yearly',
            threshold:String(r.threshold??'').replace(/(\.\d*?)0+$/,'$1').replace(/\.$/,''),
            channels:(r.channels||'').split(',').filter(Boolean)};
    },
    ruleSummary(id){
        const r=this.ruleDraft(id);
        return [r.restock?'补货':'',r.price_drop?'任意降价':r.threshold?'降至 '+r.threshold:''].filter(Boolean).join(' · ')||'提醒已关闭';
    },
    async chooseRule(id,select){
        if(select)select.value=String(this.ruleId);
        if(admin||!this.subscribed.has(+id)||!this.byId[id]||this.busy||this.loading)return;
        if(this.page!=='preferences'){
            this.ruleId=+id;
            await this.go('preferences');return;
        }
        if(this.ruleId===+id||!await this.allowLeave())return;
        this.ruleId=+id;this.inline=this.ruleDraft(id);this.err='';this.dirty=false;
    },
    async saveRule(){
        if(admin||!this.ruleProduct||!this.dirty||this.busy||this.loading)return;
        const id=this.ruleId,values=clone(this.inline);
        this.busy=true;this.err='';
        try{
            await this.request('/workspace',{op:'subscription',id,...values});
            this.db.preferences.rules[id]={...values,channels:values.channels.join(',')};
            this.inline=this.ruleDraft(id);this.dirty=false;msg.success('已保存此套餐的订阅偏好');
        }catch(e){this.err=e.message}finally{this.busy=false}
    },
    async readSessions(){
        if(!this.onSessions||this.deviceAbort||this.busy)return;
        const control=new AbortController();
        this.deviceAbort=control;this.err='';
        try{
            const data=await this.request('/api/desk?section=sessions',null,control.signal);
            if(!control.signal.aborted)this.deviceLog=data;
        }catch(e){if(!control.signal.aborted)this.err=e.message}
        finally{if(this.deviceAbort===control)this.deviceAbort=null}
    },
    async revokeDevice(device){
        if(!this.onSessions||device.current||this.busy||this.deviceAbort||!await confirm('确认让这台 '+device.client+' 设备退出登录？'))return;
        this.busy=true;this.err='';
        try{
            await this.request('/workspace',{op:'revoke',id:device.id});
            if(this.deviceLog)this.deviceLog.devices=this.deviceLog.devices.filter(d=>d.id!==device.id);
            msg.success('已让该设备退出登录');
        }catch(e){if(this.onSessions)this.err=e.message}finally{this.busy=false}
    },
    async generateRecovery(form){
        if(admin||this.busy||this.loading||this.recoveryCode||!await confirm('生成新恢复码后，原恢复码立即失效。确认生成？'))return;
        if(this.page!=='recover')return;
        this.busy=true;this.err='';
        try{
            const result=await this.request('/workspace',{op:'recovery',password:form.elements.password.value});
            this.recoveryCode=result.code;this.dirty=true;
        }catch(e){this.err=e.message}finally{form.reset();this.busy=false}
    },
    refreshNotices(){document.dispatchEvent(new Event('notice-center-refresh'))},
    async markInbox(state,items){
        if(this.busy||!items.length||admin)return;
        const keys=items.map(m=>m.key);
        this.busy=true;
        try{
            await this.request('/api/inbox',{state,keys});
            const ids=new Set(keys);
            for(const m of this.db.messages)if(ids.has(m.key))m.state=state;
            msg.success('已更新 '+keys.length+' 条站内消息');
        }catch(e){msg.error(e.message)}finally{this.busy=false}
    },
    txt,
    guestResetDraft(){
        const g=this.guest;
        if(!g.data)return;
        g.draft={enabled:g.data.enabled,channels:g.data.channels.slice()};
    },
    guestPrice(r){
        const cycle=r.period==='monthly'?'月付':'年付';
        if(r.threshold==null||r.threshold==='')return cycle+'降价';
        return cycle+' ≤ '+r.threshold+' '+(r.currency||'');
    },
    guestChoose(channel,state){
        const d=this.guest.draft;
        d.channels=Object.keys(guestChannels).filter(k=>k===channel?state:d.channels.includes(k));
    },
    async fetchGuests(params={}){
        if(!this.onGuests||this.guestPending)return;
        const g=this.guest;
        g.query={...g.query,...params};g.selected=[];g.error='';g.loading=true;
        const control=new AbortController();g.abort=control;
        const timer=setTimeout(()=>control.abort(),18000);
        try{
            const fetchPage=()=>this.request('/api/guest-admin?'+new URLSearchParams(g.query),null,control.signal);
            let d=await fetchPage();
            if(g!==this.guest||!this.onGuests)return;
            // Deleting the last row on a page may put the cursor past the last page.
            if(d.page>1&&!d.items?.length&&d.per_page>0&&d.page>Math.ceil(d.total/d.per_page)){
                g.query.page=Math.max(1,Math.ceil(d.total/d.per_page));d=await fetchPage();
                if(g!==this.guest||!this.onGuests)return;
            }
            if(!Array.isArray(d.items)||!Array.isArray(d.channels)||!d.counts||!d.page||!d.per_page||
                d.preview!==this.preview||(!d.preview&&(!Array.isArray(d.available)||typeof d.alerts_enabled!=='boolean'||typeof d.site_enabled!=='boolean')))
                throw Error('订阅数据格式异常，请重试。');
            const keep=this.guestChanged;
            g.data=d;g.query.page=d.page;g.at=new Date().toLocaleTimeString('zh-CN',{hour12:false});
            if(!keep)this.guestResetDraft();
        }catch(e){
            if(g!==this.guest||!this.onGuests)return;
            if([401,403,419].includes(e.status))g.data=null;
            g.error=control.signal.aborted?'读取超时，请稍后重试。':e.message||'订阅列表读取失败。';
        }finally{
            clearTimeout(timer);g.loading=false;g.abort=null;
        }
    },
    guestFilter(params={}){
        this.fetchGuests({page:1,q:this.guest.input.trim(),...params});
    },
    async changeGuests(action,rows=[]){
        if(!this.onGuests||this.guestPending||this.guest.error)return;
        const g=this.guest;
        let payload={action};
        if(action==='settings'){
            if(!this.guestChanged)return;
            if(g.draft.enabled&&this.guestBlock)return msg.warning(this.guestBlock);
            payload={...payload,enabled:g.draft.enabled,channels:g.draft.channels.slice()};
        }else{
            const expected={pause:'active',resume:'paused'}[action];
            const ids=rows.filter(r=>action==='delete'||r.status===expected).map(r=>r.id);
            if(!ids.length||ids.length>100)return;
            if(action==='delete'&&!await confirm('将永久删除选中的 '+ids.length+' 条游客订阅及其接收信息，无法恢复。不会删除套餐或注册用户的订阅。','删除游客订阅'))return;
            if(g!==this.guest||!this.onGuests||this.guestPending)return;
            payload.ids=ids;
        }
        g.saving=true;
        try{
            const result=await this.request('/api/guest-admin',payload);
            if(g!==this.guest||!this.onGuests)return;
            if(action==='settings'){g.data.enabled=payload.enabled;g.data.channels=payload.channels.slice()}
            msg.success(result.message||'操作成功');
        }catch(e){
            if(g!==this.guest||!this.onGuests)return;
            if([401,403,419].includes(e.status)){g.data=null;g.error=e.message}
            else msg.error(e instanceof TypeError?'操作结果不明，请刷新列表核对后再操作。':e.message);
            return;
        }finally{g.saving=false}
        await this.fetchGuests();
    },
    runCount(n){return n==null||!Number.isFinite(+n)?'—':Number(n).toLocaleString('zh-CN')},
    runDuration(ms){
        if(ms==null||!Number.isFinite(+ms))return '—';
        const n=Math.max(0,Math.round(+ms));
        if(n<1000)return n+' ms';
        if(n<60000)return (n/1000).toFixed(2)+' 秒';
        if(n<3600000)return Math.floor(n/60000)+' 分 '+String(Math.floor(n/1000)%60).padStart(2,'0')+' 秒';
        return Math.floor(n/3600000)+' 时 '+Math.floor(n/60000)%60+' 分';
    },
    runRatio(n,total){return total>0?Math.max(0,Math.min(100,100*(+n||0)/total)):0},
    runState(r){
        return ({success:'已完成',partial:'部分异常',running:'检测中',failed:'失败',interrupted:'已中断'})[r.status]||'未知';
    },
    runMode(r){return ({all:'全量检测',scheduled:'定时检测',calibrate:'静默校准'})[r.mode]||'库存检测'},
    runSelect(r,scroll=false){
        this.runPick=r.id===this.runRows[0]?.id?null:r.id;
        if(scroll)this.$nextTick(()=>this.$refs.runTop?.scrollIntoView({block:'start'}));
    },
    runStop(){
        clearTimeout(this.runTimer);
        this.runAbort?.abort();
        this.runAbort=null;this.runLoading=false;
    },
    runVisibility(){
        if(document.hidden)this.runStop();
        else if(this.onRuns)this.fetchRuns();
    },
    async fetchRuns(){
        if(!this.onRuns||this.runLoading||document.hidden)return;
        clearTimeout(this.runTimer);
        const controller=new AbortController();
        this.runAbort=controller;
        this.runLoading=true;
        const timeout=setTimeout(()=>controller.abort(),18000);
        try{
            const data=await this.request('/api/monitor-runs',null,controller.signal);
            if(this.runAbort!==controller||!this.onRuns)return;
            if(!Array.isArray(data.runs)||!data.backlog||!Array.isArray(data.backlog.items))throw Error('运行记录格式异常，请稍后刷新。');
            this.runData=data;
            if(!data.runs.some(r=>r.id===this.runPick))this.runPick=null;
            this.runError='';
        }catch(e){
            if(this.runAbort!==controller||!this.onRuns)return;
            if([401,403,419].includes(e.status))this.runData=null;
            this.runError=controller.signal.aborted?'看板读取超时，请重试。':e.message||'看板读取失败。';
        }finally{
            clearTimeout(timeout);
            if(this.runAbort===controller){
                this.runAbort=null;this.runLoading=false;
                if(this.onRuns&&!document.hidden&&!this.runError)this.runTimer=setTimeout(()=>this.fetchRuns(),this.runLive?5000:30000);
            }
        }
    },
    can(scope){
        if(!admin||!this.ready)return false;
        const caps=this.db.caps||[];
        return this.owner||(scope!=='owner'&&(Array.isArray(caps)?caps.includes(scope):!!caps[scope]));
    },
    canVisit(key){
        if(key==='guests'||key==='schedule')return admin&&this.ready&&(this.db.owner===true||+this.db.owner===1);
        if(key==='runs')return admin&&this.ready&&(this.db.owner===true||+this.db.owner===1||this.db.caps?.includes?.('monitor')||!!this.db.caps?.monitor);
        if(!admin)return true;
        const scope=({discovery:'monitor',settings:'content',users:'users',audit:'reports',statistics:'reports',submissions:'reviews',channels:'owner',system:'owner',alerts:'owner'})[key];
        if(key==='trash')return this.can('catalog')||this.can('purge');
        return !scope||this.can(scope);
    },
    resetSelection(){this.currentPage=1;this.selected=[];this.findSelection=[]},
    async showDiscovery(v){
        if(this.dirty&&!await confirm('放弃当前未保存的修改？'))return;
        this.findShop=v.id;this.dirty=false;
        await this.go('discovery');
    },
    findPick(which){
        const old=new Set(this.findSelection);
        this.findSelection=which==='inverse'?this.findAllowed.filter(id=>!old.has(id)):which==='all'?this.findAllowed.slice():[];
    },
    async findAdd(){
        if(!this.findPicked.length||!this.can('monitor')||!this.can('catalog')||this.loading||this.busy)return;
        const ids=this.findPicked.slice();
        await this.execute({action:'catalog_add',id:this.findVendor.id,version:this.findFeed.version,pids:ids});
    },
    async refreshCatalog(){
        if(!this.findFeed||!this.can('monitor')||this.busy||this.loading)return;
        await this.execute({action:'catalog_refresh',id:this.findVendor.id});
    },
    autoFill(item=null){
        if(!this.newProduct)return;
        const p=this.draft, pid=String(p.pid||'').trim();
        const row=item||this.matches.find(i=>String(i.pid)===pid);
        const keys=Object.keys(this.autoValues);
        for(const key of keys)if(p[key]===this.autoValues[key])p[key]=key==='currency'?'USD':'';
        this.autoValues={};this.autoNote='';
        if(!row||+row.known||String(row.pid)!==pid)return;
        const from={...(row.draft||{}),name:txt(row.name)};
        for(const k of ['name','place','route','remark','cpu','ram','disk','frame','ip4','ip6','flow','bandwidth','monthly','yearly','currency','price_extra','vurl','buy']){
            if(from[k]!==undefined&&from[k]!==''&&(!p[k]||(k==='currency'&&p[k]==='USD'))){
                p[k]=from[k];this.autoValues[k]=from[k];
            }
        }
        const count=Object.keys(this.autoValues).length;
        this.autoNote='已匹配 PID '+pid+' · 自动填入 '+count+' 项，保留手动填写的内容。';
    },
    applyPid(pid){
        if(!this.newProduct||!pid)return;
        this.draft.pid=String(pid);
        this.dirty=true;this.autoFill();
    },
    jumpPage(n){
        this.currentPage=Math.max(1,Math.min(n,this.maxPage));
        this.$nextTick(()=>document.querySelector('[data-results]')?.scrollIntoView({block:'start'}));
    },
    blockedReason(row){
        if(!admin)return '仅管理员可操作';
        if(!['vendors','users'].includes(this.page))return '';
        if(row.can_delete===true||+row.can_delete===1)return '';
        return String(row.blocked_reason||'存在关联或受保护');
    },
    pick(scope){
        if(!this.selectable||this.busy||this.loading)return;
        switch(scope){
          case 'none':this.selected=[];break;
          case 'all':this.selected=this.eligibleIds.slice();break;
          case 'inverse':this.selected=this.eligibleIds.filter(id=>!this.picked.has(id));break;
          case 'page':{
             const keep=this.picked;
             this.selected=this.allPage?this.selected.filter(id=>!this.pageIds.includes(id)):[...new Set([...keep,...this.pageIds])];break;
          }
        }
    },
    async changeRows(action,row=null,empty=false){
        if(!admin||this.busy||this.loading||this.risk)return;
        const scopeKey=({remove_many:'catalog',restore_many:'catalog',purge_many:'purge'})[action]||'owner';
        if(!this.can(scopeKey))return;
        const current=this.page;
        const choices=row?[row]:empty?this.removed:this.eligible.filter(r=>this.picked.has(+r.id));
        if(!choices.length||choices.some(r=>this.blockedReason(r)))return;
        const ids=choices.map(r=>+r.id);
        if(ids.some(id=>!Number.isSafeInteger(id)||id<1)){msg.error('记录编号异常，已取消操作。');return}if(ids.length>5000){msg.error('单次最多操作 5000 条，请分批选择。');return}
        const soft=action==='remove_many',restore=action==='restore_many';
        if(soft&&!choices.every(r=>!r.deleted_at)||['purge_many','restore_many'].includes(action)&&!choices.every(r=>r.deleted_at))return;
        if(!['remove_many','restore_many','purge_many',this.extraDelete].includes(action))return;
        const n=ids.length,scope=row?'当前记录':empty?'全部回收站记录（包括未匹配当前筛选的记录）':'所选记录（含跨页选择）';
        const label=empty?'清空回收站':soft?'移入回收站':restore?'恢复套餐':'永久删除'+this.entity;
        const summary=choices.slice(0,5).map(r=>'#'+r.id+' '+txt(r.name).slice(0,46)).join('、')+(n>5?' 等':'');
        const note=soft?'这些套餐将从列表移除、停止检测并取消待发提醒，可在回收站恢复。':restore?'恢复后将重新校准，不沿用回收前的库存。':action==='purge_many'?'将一并清除检测、库存、价格及点击历史和投递记录。仍有关联订阅或收藏时，整批不删除。此操作不可恢复。':'该操作不可撤销，不进入回收站。';
        if(!await confirm(scope+'：'+n+' 条\n'+summary+'\n\n'+note,label))return;
        if(this.page!==current||this.busy||this.loading)return;
        if(soft||restore){await this.execute({action,ids},this.drawer);return}
        this.risk={action,ids,scope,label,summary,current};this.ack='';
        await this.$nextTick();this.$refs.riskDialog.showModal();
    },
    cancelRisk(){if(this.$refs.riskDialog?.open)this.$refs.riskDialog.close();this.risk=null;this.ack=''},
    async permanent(){
        if(this.busy||this.loading||!this.risk||this.risk.current!==this.page||this.ack!==this.confirmText)return;
        const {action,ids}=this.risk;
        const request={action,ids,confirm:this.ack};this.cancelRisk();
        await this.execute(request,this.drawer);
    },
    moveColumn(index,by){
        const list=this.homeColumns.slice();
        if(index===0||index+by<1||index+by>=list.length)return;
        [list[index],list[index+by]]=[list[index+by],list[index]];
        this.inline.columns=list.join(',');this.dirty=true;
    },
    toggleColumn(key,enabled){
        if(key==='name')return;
        const list=this.homeColumns.filter(x=>x!==key);if(enabled)list.push(key);
        this.inline.columns=list.join(',');this.dirty=true;
    },

    pickHistory(date){this.historyMonth=date.slice(0,7);this.historyDay=date},
    historyEntry(date){
        const records=[...(this.historyMap.get(date)?.values()||[])];
        const restock=records.reduce((s,t)=>s+t.restock,0),sold=records.reduce((s,t)=>s+t.sold,0);
        const valid=date<=this.today&&(date>=this.historyStart||!!records.length);
        const summary=date+' · '+(records.length?'补货 '+restock+' 次 / 售罄 '+sold+' 次':valid?'没有可见记录':'不在统计范围');
        return {date,records,restock,sold,summary,valid};
    },
    syncTheme(){document.documentElement.classList.toggle('dark',this.dark)},
    theme(){this.dark=!this.dark;this.syncTheme();try{localStorage.setItem('deskTheme',this.dark?'night':'day')}catch{}},
    found(...values){return !this.q.trim()||values.map(txt).join(' ').toLowerCase().includes(this.q.trim().toLowerCase())},
    stock(value){return value==null?'待核实':+value===1?'有货':'缺货'},
    paused(p){
        return p.state==='paused'||+this.db.settings.monitor_enabled===0||+p.enabled===0||+p.monitor===0||+this.byVendor[p.vendor_id]?.monitor===0||+this.byVendor[p.vendor_id]?.enabled===0;
    },
    status(p){
        if(p.deleted_at)return {key:'other',label:'已归档'};
        if(this.paused(p))return {key:'other',label:'已暂停'};
        if(p.state==='stale'||+p.stale===1)return {key:'other',label:'数据过期'};
        if(['pending','unknown'].includes(p.state)||+p.failures>0||p.stock==null)return {key:'other',label:p.checked_at?'待核实':'尚未检测'};
        return {key:+p.stock===1?'yes':'no',label:this.stock(p.stock)};
    },
    eventLabel(r){return this.stock(r.old_stock)+' → '+this.stock(r.stock)},
    date(x){return x?String(x).replace('T',' ').slice(0,19):'—'},
    tierTime(value){
        const n=Number(value);
        if(!(n>0)||!Number.isFinite(n))return '—';
        if(n%1440===0)return n/1440+' 天';
        if(n%60===0)return n/60+' 小时';
        return n+' 分钟';
    },
    tierText(p){
        if(p.deleted_at||this.paused(p))return '已暂停';
        return [p.tier_label,+p.interval_min>0?this.tierTime(p.interval_min):''].filter(Boolean).join(' · ')||'—';
    },
    tierNext(p){
        return p.deleted_at||this.paused(p)?'—':p.next_at?this.date(p.next_at):'待调度';
    },
    title(id){return txt(this.byId[id]?.name)||'套餐 #'+id},
    route(filter=''){
        this.recoveryCode='';
        this.cancelRisk();this.inboxView='all';this.currentPage=1;this.findStatus='all';this.findSelection=[];this.page=this.canVisit(hash())?hash():'overview';this.mobile=false;this.drawer=false;this.q='';this.vendor='';this.state=filter;this.selected=[];this.err='';this.dirty=false;this.resetForm();window.scrollTo(0,0);
    },
    async allowLeave(){
        if(!admin&&this.busy&&['preferences','recover','sessions'].includes(this.page))return false;
        return !this.dirty||await confirm(this.recoveryCode?'离开后将无法再次查看此恢复码。已妥善保存？':'未保存的内容会丢失，确认离开？');
    },
    async go(page,filter=''){
        if(!this.canVisit(page)||!await this.allowLeave())return;
        if(location.hash!=='#'+page)history.pushState(null,'','#'+page);this.route(filter);
    },
    resetForm(){
        if(!admin&&this.page==='preferences'){
            if(!this.ruleProduct)this.ruleId=+(this.historyProducts[0]?.id||0);
            this.inline=this.ruleDraft(this.ruleId);this.err='';return;
        }
        const data=this.page==='profile'?this.db.profile:this.db.settings;
        this.inline=this.page==='password'?{}:Object.fromEntries((forms[this.page]||[]).flatMap(g=>g.keys).map(k=>[k,flags.has(k)?Number(!!+data[k]):data[k]??'']));
        if(this.page==='schedule'){
            this.inline.tier_enabled=Number(!!+(data.tier_enabled??1));
            for(const g of tierGroups)for(const [k,,fallback] of g.slots)this.inline[k]=Number(data[k]??fallback);
        }
        if(this.page==='settings'){
            this.inline.columns=this.homeColumns.join(',');
            this.inline.go_seconds=Number(this.inline.go_seconds)||3;
            for(const k of ['campaign_start','campaign_end'])this.inline[k]=String(this.inline[k]||'').replace(' ','T').slice(0,16);
        }
        if(this.page==='channels')this.inline.notification_template=String(this.inline.notification_template||'').replace(/^.*\{(?:测评链接|ceping)\}.*$/gmi,'').trim();
    },
    async request(url,body,signal){
        const r=await fetch(url+(asUser?(url.includes('?')?'&':'?')+'mode=user':''),{method:body?'POST':'GET',signal,credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','X-CSRF-TOKEN':csrf,...(body?{'Content-Type':'application/json'}:{})},body:body?JSON.stringify(body):undefined});
        if(r.status===403)throw Object.assign(Error('当前账号无权执行此操作。'),{status:r.status});
        if([401,419].includes(r.status))throw Object.assign(Error('登录状态已过期，请刷新页面并重新登录。'),{status:r.status});
        const o=await r.json().catch(()=>null);
        if(!r.ok||!o||o.ok===false)throw Error(o?.errors?Object.values(o.errors).flat().join('；'):o?.message||'操作失败，请刷新页面重试。');
        return o;
    },
    async reload(manual=false){
        if(this.loading||manual&&this.dirty&&!await confirm('刷新会放弃尚未保存的内容。继续？'))return false;
        this.loading=true;
        try{
            const d=await this.request('/api/desk');if(d.role&&d.role!==(admin?'admin':'user'))throw Error('账号角色已变更，请重新登录。');this.db={...blank(),...d};this.ready=true;
            if(!this.canVisit(this.page)){this.page='overview';history.replaceState(null,'','#overview')}
            if(!admin&&this.historyId&&!this.subscribed.has(+this.historyId)){this.historyId='';this.historyMonth='';this.historyDay=''}
            this.last=new Date().toLocaleTimeString('zh-CN',{hour12:false});this.error='';
            this.selected=[];this.findSelection=[];this.resetForm();this.dirty=false;if(this.showClock)this.checkClock();return true;
        }catch(e){this.error=e.message;return false}finally{this.loading=false}
    },
    async execute(payload,close=false){
        if(this.busy||this.loading)return;
        this.busy=true;this.err='';this.sample=null;
        try{
            const r=await this.request('/api/act',payload);
            if(payload.action==='discover'){this.discoveries=Array.isArray(r.items)?r.items:[];this.catalogChecked='';this.catalogSaved=false;this.catalogMessage=r.message||'';return}
            if(payload.action==='preview'){this.sample={id:payload.id,...r};return}
            this.dirty=false;if(close)this.drawer=false;
            if(payload.action==='password'){this.inline={};msg.success('密码已更改，正在刷新登录状态');setTimeout(()=>location.reload(),650);return}
            msg.success(r.message||'操作成功');
            await this.reload();
            if(this.kind==='detail'&&this.drawer&&this.byId[this.draft.id])this.draft=clone(this.byId[this.draft.id]);
        }catch(e){this.err=e.message;msg.error(this.err)}finally{this.busy=false}
    },
    async act(action,id){
        const ask={approve:'确认通过这条提交？审核通过后仍需人工核对域名、配置规则并添加套餐。',reject:'确认拒绝这条提交？',check:'将重新检测此套餐并更新当前站点的库存。继续？'};
        if(ask[action]&&!await confirm(ask[action]))return;
        await this.execute({action,id:+id});
    },
    open(kind,p=null,copy=false){
        this.isCopy=copy;this.autoNote='';this.autoValues={};
        this.chosen=[];this.imports=[];this.sample=null;this.err='';this.dirty=false;
        this.kind=kind;this.discoveries=null;this.catalogMessage='';this.catalogChecked='';this.catalogSaved=false;this.discoveryEnabled=0;
        const defaults={enabled:1,visible:1,monitor:1,allow_sub:1,adapter:'whmcs',interval_sec:600,timeout_sec:14,retries:1,sort:0,currency:'USD',role:'user',vendor_id:this.db.vendors[0]?.id||''};
        const source=p||defaults;
        this.draft=kind==='detail'?clone(p):Object.fromEntries((forms[kind]||[]).flatMap(g=>g.keys).map(k=>[k,flags.has(k)?Number(!!+source[k]):source[k]??'']));
        if(p&&kind!=='detail'&&!copy)this.draft.id=p.id;
        if(p&&kind==='product')for(const k of ['name','monthly','yearly'])this.draft[k]=txt(p[k]);
        if(kind==='discover'){
            const saved=(this.db.discovery||[]).find(x=>+x.vendor_id===+p.id);
            const defaults=p.slug==='bwh'?{url:'https://bwh81.net/order/catalog.json',path:'offers',idField:'product_id',nameField:'name'}:{url:'',path:'',idField:'id',nameField:'name'};
            this.draft={id:p.id,...defaults};
            if(saved){
                for(const k of Object.keys(defaults))this.draft[k]=saved[k]??defaults[k];
                this.discoveryEnabled=+saved.enabled===1?1:0;
                this.catalogChecked=saved.checked_at||'';
                this.catalogSaved=true;this.catalogMessage=saved.message||'';
                if(saved.checked_at||saved.message||saved.items?.length)this.discoveries=Array.isArray(saved.items)?clone(saved.items):[];
            }
        }
        if(copy){this.draft.name=txt(p.name)+' · 副本';this.draft.enabled=0;this.draft.visible=0;this.draft.monitor=0}
        if(kind==='product'&&!p&&this.page==='discovery'&&this.findVendor)this.draft.vendor_id=this.findVendor.id;
        this.drawer=true;
    },
    async cancel(){if(!this.busy&&(!this.dirty||await confirm('放弃当前未保存的修改？'))){this.dirty=false;this.drawer=false;this.err=''}},
    async save(event,saveRule=false){
        const kind=this.scene;const data=clone(this.editing);this.err='';
        const scope=({product:'catalog',vendor:'catalog',bulk:'catalog',import:'catalog',discover:'monitor',user:'owner',channels:'owner',settings:'content',system:'owner',schedule:'owner'})[kind];
        if(scope&&!this.can(scope)){msg.error('当前账号没有保存权限。');return}
        try{
            if(kind==='discover'){
                if(!String(data.idField||'').trim()||!String(data.nameField||'').trim())throw Error('请填写编号字段和名称字段。');
                try{
                    const url=new URL(data.url);
                    if(url.protocol!=='https:'||url.username||url.password||url.port||url.hash)throw Error();
                    const hosts=String(this.byVendor[data.id]?.domains||'').toLowerCase().split(/[，,\s]+/);
                    if(!hosts.includes(url.hostname.toLowerCase()))throw Error();
                }catch{throw Error('请使用此商家允许域名下的公开 HTTPS 目录链接。')}
                if(saveRule){
                    await this.execute({action:'discovery_settings',...data,enabled:+this.discoveryEnabled},true);return;
                }
                this.discoveries=null;this.catalogMessage='';
                await this.execute({action:'discover',...data});return;
            }
            if(kind==='schedule'){
                for(const {slots,min,max} of tierGroups)for(const [k,label] of slots){
                    if(!Number.isInteger(data[k])||data[k]<min||data[k]>max)throw Error(label+'间隔应为 '+min+'–'+max+' 分钟的整数。');
                }
            }
            if(kind==='settings'){
                if(!Number.isInteger(+data.go_seconds)||+data.go_seconds<1||+data.go_seconds>10)throw Error('跳转时间应为 1 到 10 秒。');
                if(data.campaign_start&&data.campaign_end&&data.campaign_start>=data.campaign_end)throw Error('活动结束时间应晚于开始时间。');
                data.campaign_start=data.campaign_start.replace('T',' ');data.campaign_end=data.campaign_end.replace('T',' ');
                for(const key of ['logo_path','favicon_path'])if(data[key]&&!/^\/static\/(?:[a-z0-9_-]+\/)*[a-z0-9_-]+\.(?:png|jpg|jpeg|webp|gif|ico)$/i.test(data[key]))throw Error('请使用同站 /static/ 下的安全图片路径。');
            }
            if(kind==='channels'&&this.previewProblem)throw Error(this.previewProblem);
            if(kind==='import'){
              if(!this.imports.length)throw Error('请先选择有效的 CSV 文件。');
              if(await confirm('确认新增 '+this.imports.length+' 个套餐？此操作不会覆盖已有记录。'))await this.execute({action:'import',data:this.imports},true);return;
            }
            if(kind==='product'&&data.id){const p=this.byId[data.id];for(const k of ['name','monthly','yearly'])if(p&&data[k]===txt(p[k]))data[k]=p[k]??'';}
            if(data.rule_json&&(kind!=='bulk'||this.chosen.includes('rule_json')))JSON.parse(data.rule_json);
            if(kind==='bulk'){
                if(!this.chosen.length)throw Error('请先勾选要更新的字段。');if(this.selected.length>500)throw Error('单次最多修改 500 条记录。');
                if(await confirm('确认修改 '+this.selected.length+' 个套餐的 '+this.chosen.length+' 个字段？'))await this.execute({action:kind,ids:this.selected,data:Object.fromEntries(this.chosen.map(k=>[k,data[k]]))},true);return;
            }
            // Native minlength counts UTF-16 units; match the server's character count too.
            if((kind==='password'||kind==='user')&&data.password&&Array.from(data.password).length<this.passwordMin)throw Error('密码至少需要 '+this.passwordMin+' 个字符。');
            if(kind==='password'){
                if(data.password!==data.again)throw Error('两次输入的密码不一致。');
                await this.execute({action:kind,current:data.current,password:data.password});return;
            }
            if(kind==='submit'){await this.execute({action:kind,...data},true);return}
            if(kind==='user'&&data.id&&!data.password)delete data.password;
            await this.execute({action:['system','schedule','channels'].includes(kind)?'settings':kind,data},this.drawer);
        }catch(e){this.err=e.message;msg.error(e.message)}
    },
    channelList(){return String(this.inline.channels||'').split(',').map(x=>x.trim()).filter(Boolean)},
    toggleChannel(key,on){
        const set=new Set(this.channelList());if(on)set.add(key);else set.delete(key);
        this.inline.channels=Array.from(set).join(',');this.dirty=true;
    },
    async generateBuy(){
        if(!this.can('catalog')||this.scene!=='product'||this.busy)return;
        const p=this.draft,v=this.byVendor[p.vendor_id];
        try{
            if(!v)throw Error('请先选择商家。');
            let raw=String(v.aff||'').trim().replace(/^\?/,'');
            if(!raw)throw Error('请先在商家管理中配置推广参数。');
            const bwh=v.adapter==='bwh'||v.slug==='bwh';
            if(bwh&&/^\d+$/.test(raw))raw='aff='+raw;
            if(raw.includes('#')||!raw.split('&').every(part=>/^[A-Za-z0-9_.-]+=.+$/.test(part)))throw Error('商家推广参数格式不正确，例如 aff=123&ref=abc。');
            const params=new URLSearchParams(raw);
            const names=new Set();
            for(const [key,value] of params){
                if(names.has(key.toLowerCase())||['pid','a'].includes(key.toLowerCase())||!value.trim())throw Error('推广参数重复、留空或占用了商品字段，请修改商家设置。');
                names.add(key.toLowerCase());
            }
            let url;
            try{url=new URL(p.vurl)}catch{throw Error('请先填写有效的检测地址。')}
            const hosts=String(v.domains||'').toLowerCase().split(/[，,\s]+/);
            if(url.protocol!=='https:'||url.username||url.password||url.port||!hosts.includes(url.hostname))throw Error('检测地址应为该商家允许域名下的 HTTPS 地址。');
            url.hash='';
            if(bwh){
                const aff=params.get('aff');
                if(!aff||!/^\d+$/.test(aff))throw Error('搬瓦工推广参数需要数字 aff 编号，例如 aff=123。');
                const addressPid=url.searchParams.get('pid'),pid=String(p.pid||addressPid||'').trim();
                if(!/^[1-9]\d*$/.test(pid)||pid!==addressPid||url.searchParams.getAll('pid').length!==1)throw Error('请核对检测地址中的 pid 与套餐产品编号。');
                url.pathname='/aff.php';url.search='';url.searchParams.set('aff',aff);url.searchParams.set('pid',pid);params.delete('aff');
            }
            for(const [key,value] of params)url.searchParams.set(key,value);
            const generated=url.href;
            if(generated===p.buy){msg.info('现有购买地址与生成结果一致。');return}
            if(p.buy&&!await confirm('原地址：'+p.buy+'\n\n新地址：'+generated+'\n\n仅替换此处草稿，保存套餐后才会生效。','替换现有购买地址？'))return;
            if(this.scene!=='product'||this.draft!==p)return;
            p.buy=generated;this.dirty=true;this.err='';
            msg.success('已填入购买地址，尚未保存。');
        }catch(e){msg.error(e.message)}
    },

    discovered(item){
        if(!this.can('catalog')||!this.can('monitor')||this.busy||+item.known===1)return;
        const vendorId=this.drawer&&this.kind==='discover'?this.draft.id:this.findVendor.id;
        this.open('product');
        Object.assign(this.draft,{pid:String(item.pid??''),vendor_id:vendorId,enabled:0,visible:0,monitor:0,notify:0});
        this.autoFill(item);
    },
    async review(p){
        if(p.status!=='approved'||!this.can('catalog'))return;
        this.open('product');this.draft.name=txt(p.name);this.draft.vurl=p.url;this.draft.remark=p.note||'';
        this.draft.enabled=0;this.draft.visible=0;this.draft.monitor=0;this.draft.notify=0;this.dirty=true;
    },
    exportCsv(){
        const rows=this.selected.length?this.list.filter(p=>this.selected.includes(+p.id)):this.rows;
        const s=[csvColumns,...rows.map(p=>csvColumns.map(k=>csvProtect(String(p[k]??''))))].map(r=>r.map(s=>'"'+s.replace(/"/g,'""')+'"').join(',')).join('\r\n');
        const a=document.createElement('a');a.href=URL.createObjectURL(new Blob(['\uFEFF',s],{type:'text/csv;charset=utf-8'}));a.download='vps-products.csv';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),5000);
    },
    async readCsv(e){
        this.imports=[];this.err='';const file=e.target.files[0];if(!file)return;
        try{if(file.size>1024*1024)throw Error('仅支持 1 MB 以内的 CSV 文件。');const list=parseCsv(await file.text());if(!list.length)throw Error('没有可导入的数据。');if(list.length>500)throw Error('单次最多导入 500 条记录。');this.imports=list;this.dirty=true}catch(e){this.err=e.message}
    },
    async logout(){if(await confirm('确认退出当前账号？')){this.dirty=false;document.getElementById('end').submit()}}
 }
});
})();



