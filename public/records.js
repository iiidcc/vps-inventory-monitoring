'use strict';
const all=document.querySelector('#all');
if(all){
 const ids=[...document.querySelectorAll('[name="ids[]"]:enabled')],remove=document.querySelector('#remove');
 function render(){
    const n=ids.filter(x=>x.checked).length;
    all.disabled=!ids.length; all.checked=!!n&&n===ids.length;all.indeterminate=n>0&&n<ids.length;
    remove.textContent='删除所选（'+n+'）';remove.disabled=!n;
 }
 all.onchange=()=>{ids.forEach(el=>el.checked=all.checked);render()};
 ids.forEach(el=>el.onchange=render);render();
}
