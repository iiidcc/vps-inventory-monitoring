(() => {
  const status=document.querySelector('#status'),bar=document.querySelector('#progress'),pause=document.querySelector('#pause'),next=document.querySelector('#continue');
  const total=Number(status.dataset.seconds)*1000;
  let left=total, last=performance.now(), stopped=false, done=false;
  pause.hidden=false;
  function toggle(force){
    stopped=force;last=performance.now();
    pause.textContent=stopped?'继续跳转':'暂停跳转';
    if(stopped)status.textContent='已暂停自动跳转';
  }
  pause.onclick=()=>toggle(!stopped);
  document.addEventListener('visibilitychange',()=>{last=performance.now()});
  addEventListener('pageshow',e=>{if(e.persisted){done=false;left=total;toggle(true)}});
  next.addEventListener('click',()=>{done=true});
  setInterval(()=>{
    const t=performance.now();
    if(!document.hidden&&!stopped&&!done){
      left=Math.max(0,left-(t-last));
      status.textContent='将在 '+Math.ceil(left/1000)+' 秒后前往商家页面';
      bar.style.width=(left*100/total)+'%';
      if(left===0){done=true;location.replace(next.href)}
    }
    last=t;
  },100);
})();
