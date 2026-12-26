// The status call is read-only. Copy buttons never submit a command to the site.
import { ElMessage as toast } from 'element-plus/es/components/message/index.mjs'

const states = {
  waiting:   ['等待首次接入','先到宝塔添加一次任务。保存后等一两分钟，这里会自动显示运行结果。'],
  untracked: ['已有检测记录','还没收到新脚本的运行回报。先核对原有任务，不要再建一条。'],
  unknown:   ['需要核对','运行回报不完整，请核对脚本版本和服务器时间。'],
  late:      ['回报延迟','请查看宝塔任务日志，确认任务还在运行、PHP 版本正确。不要重复添加。'],
  running:   ['正在检测','本轮尚未结束，下一次唤醒不会重复启动。'],
  failed:    ['本轮执行失败','请查看宝塔任务日志和本站运行记录，不要重复添加任务。'],
  checked:   ['已接入','本轮已执行。各套餐的检测结果请查看「监控运行看板」。'],
  paused:    ['监控已暂停','任务已接入，仍会定期报到。打开下方监控开关并保存即可恢复。'],
  idle:      ['已接入','这一分钟无需另开一轮检测，任务会继续运行。']
}
export default {
  data:()=>({clock:null, clockError:'', clockRequest:null, clockTimer:0, clockMode:'once'}),
  computed:{
    showClock(){return this.page==='schedule' && this.owner && this.ready},
    clockInfo(){return states[this.clock?.status]||states.unknown},
    clockActive(){return ['running','checked','idle'].includes(this.clock?.status)},
    clockSource(){return ({once:'单次脚本',daemon:'常驻进程',existing:'原有计划任务'})[this.clock?.source]||'未识别'},
    clockBoot(){return this.clock?.[this.clockMode]||''}
  },
  watch:{
    showClock(active){active?this.checkClock():this.stopClock()}
  },
  mounted(){document.addEventListener('visibilitychange',this.clockVisible)},
  beforeUnmount(){this.stopClock();document.removeEventListener('visibilitychange',this.clockVisible)},
  methods:{
    clockVisible(){
      if(!this.showClock)return
      document.hidden?this.stopClock():this.checkClock()
    },
    stopClock(){
      clearTimeout(this.clockTimer)
      this.clockRequest?.abort()
      this.clockRequest=null
    },
    async checkClock(){
      if(!this.showClock||this.clockRequest||document.hidden)return
      clearTimeout(this.clockTimer)
      const req=new AbortController()
      this.clockRequest=req
      const limit=setTimeout(()=>req.abort(),12000)
      try{
        const data=await this.request('/api/inventory-worker',null,req.signal)
        if(req!==this.clockRequest)return
        if(!this.clock&&data.source==='daemon')this.clockMode='daemon'
        this.clock=data;this.clockError=''
      }catch(e){
        if(req===this.clockRequest)this.clockError=req.signal.aborted?'读取超时，请稍后重试。':e.message
      }finally{
        clearTimeout(limit)
        if(req===this.clockRequest){
          this.clockRequest=null
          if(this.showClock&&!document.hidden)this.clockTimer=setTimeout(()=>this.checkClock(),30000)
        }
      }
    },
    async copyClock(id){
      const el=document.getElementById(id)
      if(!el?.value)return
      try{
        await navigator.clipboard.writeText(el.value)
      }catch{
        el.focus();el.select()
        try{if(!document.execCommand('copy'))throw Error()}
        catch{toast.warning('浏览器限制了复制。内容已选中，请使用复制菜单。');return}
      }
      toast.success('已复制，请粘贴到宝塔对应的输入框。')
    }
  }
}
