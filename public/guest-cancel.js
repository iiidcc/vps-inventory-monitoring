'use strict';
(() => {
    let token=location.hash.slice(1);
    const button=document.getElementById('cancel');
    const show=(title,text)=>{
        document.getElementById('title').textContent=title;
        document.getElementById('detail').textContent=text;
    };
    if (!/^[0-9a-f]{64}$/.test(token)){
        show('链接不完整','请从订阅成功页面打开完整的专属退订链接。');
        button.hidden=true;
        return;
    }
    button.disabled=false;
    button.addEventListener('click',async()=>{
        if (button.disabled || !token) return;
        button.disabled=true;
        try{
            const res=await fetch('/api/guest/cancel',{method:'POST',credentials:'same-origin',
                headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':button.dataset.csrf},
                body:JSON.stringify({token})});
            if(!res.ok) throw Error('retry');
            const data=await res.json();
            token='';
            history.replaceState(null,'',location.pathname);
            show('退订处理结果',data.message);
            button.hidden=true;
        }catch{
            show('暂时无法确认结果','请稍后刷新页面再试。重复确认不会影响其他订阅。');
            button.disabled=false;
        }
    });
})();
