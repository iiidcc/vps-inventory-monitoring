import {ElMessage as toast} from 'element-plus/es/components/message/index.mjs'
import './order.css'

const same=(a,b)=>a.length===b.length&&a.every((v,i)=>b[i]===v)
const ids=rows=>rows.map(row=>Number(row.id))
function move(list,from,to){
  const next=list.slice()
  next.splice(to,0,...next.splice(from,1))
  return next
}

// Keep the table in its original order until the server acknowledges the move.
// A short-lived ghost follows the pointer; no duplicate links or form controls.
export default {
  data:()=>({orderHint:'',savingOrder:false,stopDrag:null,undoOrder:null}),
  computed:{
    canOrder(){return this.admin&&this.page==='products'&&this.can('catalog')},
    orderScope(){return this.canOrder?ids(this.currentRows).join(','):''}
  },
  watch:{
    orderScope(){this.stopDrag?.()},
    loading(active){if(active){this.stopDrag?.();this.undoOrder=null;this.orderHint=''}}
  },
  beforeUnmount(){this.stopDrag?.()},
  methods:{
    async persistOrder(next,focusId,undo=false){
      if(!this.canOrder||this.busy||this.loading||this.drawer)return
      const original=ids(this.list),subset=new Set(next)
      const before=original.filter(id=>subset.has(id))
      if(next.length<2||before.length!==next.length||same(next,before))return
      let i=0
      const expected=original.map(id=>subset.has(id)?next[i++]:id)
      this.busy=this.savingOrder=true
      this.orderHint=''
      try{
        const result=await this.request('/api/product-order',{original,ids:next})
        if(result.ok!==true||!Array.isArray(result.order)||!same(expected,result.order)
          ||!same(ids(this.list),original)||!expected.every(id=>Object.hasOwn(result.weights||{},id)))
          throw Error('排序结果未确认，请刷新后核对。')
        const indexed=this.byId,removed=this.removed
        this.db.products=[...expected.map(id=>({...indexed[id],sort:result.weights[id]})),...removed]
        this.undoOrder=undo?null:{ids:before,focusId}
        this.orderHint=undo?'已撤销上次排序':'排序已保存'
        toast.success(this.orderHint)
      }catch(e){
        this.orderHint=e.message||'保存结果未确认，请刷新后核对。'
        this.undoOrder=null
        toast.error(this.orderHint)
      }finally{
        this.busy=this.savingOrder=false
        if(this.canOrder&&focusId){
          await this.$nextTick()
          const grip=document.querySelector('tr[data-order-id="'+focusId+'"] .orderGrip')
          grip?.focus({preventScroll:true})
          if(grip&&grip.getBoundingClientRect().top<65)grip.scrollIntoView({block:'center'})
          else grip?.scrollIntoView({block:'nearest'})
        }
      }
    },
    shiftOrder(e,id){
      if(!this.canOrder||!e.altKey||!['ArrowUp','ArrowDown'].includes(e.key))return
      e.preventDefault()
      if(this.stopDrag||e.repeat)return
      const list=ids(this.currentRows),from=list.indexOf(+id),to=from+(e.key==='ArrowUp'?-1:1)
      if(from>=0&&to>=0&&to<list.length)this.persistOrder(move(list,from,to),+id)
    },
    startOrder(e,p){
      if(!this.canOrder||this.busy||this.loading||this.drawer||this.stopDrag||!e.isPrimary||e.button!==0)return
      const button=e.currentTarget,tr=button.closest('tr'),table=tr.closest('table')
      const rows=[...table.querySelectorAll('tr[data-order-id]')]
      const list=ids(this.currentRows),from=rows.indexOf(tr),pointer=e.pointerId
      if(from<0||list.length<2||list[from]!==+p.id)return
      e.preventDefault()
      const startY=e.clientY
      let x=e.clientX,y=startY,ghost=null,frame=0,to=-1
      const clear=()=>{if(to>=0)rows[to].classList.remove('dropBefore','dropAfter');to=-1}
      const aim=()=>{
        const box=table.parentElement.getBoundingClientRect()
        const target=document.elementFromPoint(Math.max(1,Math.min(innerWidth-1,x)),y)?.closest('tr[data-order-id]')
        const index=x>=box.left-12&&x<=box.right+12&&y>=0&&y<innerHeight?rows.indexOf(target):-1
        if(to===index)return
        clear()
        if(index!==from&&index>=0){
          to=index
          rows[to].classList.add(to<from?'dropBefore':'dropAfter')
        }
      }
      const scroll=()=>{
        if(!ghost)return
        const delta=y<108?-Math.min(17,(108-y)/3):y>innerHeight-60?Math.min(17,(y-innerHeight+60)/3):0
        if(delta){window.scrollBy(0,delta);aim()}
        frame=requestAnimationFrame(scroll)
      }
      const update=event=>{
        if(event.pointerId!==pointer)return
        x=event.clientX;y=event.clientY
        if(!ghost){
          if(Math.abs(y-startY)<5)return
          ghost=document.createElement('div')
          ghost.className='orderGhost'
          ghost.textContent=this.title(p.id)
          ghost.setAttribute('aria-hidden','true')
          document.body.appendChild(ghost)
          tr.classList.add('orderFrom')
          document.body.classList.add('orderingRows')
          frame=requestAnimationFrame(scroll)
        }
        ghost.style.transform='translate('+Math.max(8,Math.min(innerWidth-ghost.offsetWidth-8,x+14))+'px,'+Math.max(0,y-44)+'px)'
        aim()
      }
      const stop=()=>{
        cancelAnimationFrame(frame)
        clear()
        ghost?.remove();ghost=null
        tr.classList.remove('orderFrom')
        document.body.classList.remove('orderingRows')
        window.removeEventListener('pointermove',update)
        window.removeEventListener('pointerup',finish)
        window.removeEventListener('pointercancel',stop)
        window.removeEventListener('blur',stop)
        window.removeEventListener('keydown',escape)
        button.removeEventListener('lostpointercapture',stop)
        if(button.hasPointerCapture(pointer))button.releasePointerCapture(pointer)
        this.stopDrag=null
      }
      const escape=event=>{if(event.key==='Escape')stop()}
      const finish=event=>{
        if(event.pointerId!==pointer)return
        update(event)
        const target=to
        stop()
        if(target>=0&&target!==from&&same(list,ids(this.currentRows)))this.persistOrder(move(list,from,target),+p.id)
      }
      this.stopDrag=stop
      window.addEventListener('pointermove',update)
      window.addEventListener('pointerup',finish)
      window.addEventListener('pointercancel',stop)
      window.addEventListener('blur',stop)
      window.addEventListener('keydown',escape)
      button.addEventListener('lostpointercapture',stop)
      try{button.setPointerCapture(pointer)}catch{stop()}
    }
  }
}
