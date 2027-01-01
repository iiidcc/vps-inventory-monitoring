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
// The shell script, the monitor switch and individual sweeps have independent
// lifecycles. An old "ok" record is not evidence of a live schedule.
function describeGuard(g){
  if(!g)return null
  const reason=({
    memory:'可用内存不足',load:'服务器负载过高',metrics:'无法读取服务器资源数据',
    'pressure-memory':'内存压力过高','pressure-io':'磁盘读写等待过久',
    exit:'脚本异常退出（退出码 '+g.exit_code+'）'
  })[g.reason]||'上次执行异常'
  switch(g.status){
    case 'none':return {title:'暂无记录',message:'仅使用宝塔计划任务脚本时才有保护记录。'}
    case 'ok':return {title:'上次正常',message:'脚本记录时间：'+g.recorded_at+'。'}
    case 'eco':return {title:'上次轻量运行已完成',message:'脚本记录时间：'+g.recorded_at+'。资源偏紧，一次只查一个套餐。按级别时优先查缺货，时间允许再补查普通套餐。',tone:'active'}
    case 'running':return {title:'脚本执行中',message:'本轮开始于 '+g.recorded_at+'。',tone:'active'}
    case 'cooldown':
    case 'due':{
      const count=g.strikes>=4?'4 次或以上':g.strikes+' 次'
      const due=g.status==='due'
      const next=due?'已到复查时间（'+g.retry_at+'），等待原计划任务检查资源。':'预计下一整分钟（'+g.retry_at+'）复查资源，视情况恢复检测。'
      return {title:due?'等待复查':'暂缓执行',message:reason+'，已连续触发保护 '+count+'。'+next,tone:'wait'}
    }
    case 'legacy':return {title:'旧版保护记录',message:reason+'。尚无复查时间，请检查宝塔任务日志和脚本版本。',tone:'wait'}
    case 'blocked':return {title:'需人工恢复',message:reason+'。请检查宝塔任务日志，排除故障后按监控教程恢复原任务。',tone:'fault'}
    case 'unconfirmed':return {title:'需人工确认',message:'自 '+g.recorded_at+' 起未收到结束记录。上轮可能仍在执行，也可能已中断。请检查进程和宝塔任务日志，不要重复启动。',tone:'wait'}
    default:return {title:'状态不明',message:'无法确认保护记录，请检查文件权限、服务器时间和宝塔任务日志。',tone:'wait'}
  }
}
export default {
  data:()=>({clock:null, clockError:'', clockRequest:null, clockTimer:0, clockMode:'once', clockLimited:false}),
  computed:{
    showClock(){return this.page==='schedule' && this.owner && this.ready},
    guardInfo(){
      if(this.onRuns)return this.runError?null:describeGuard(this.runData?.guard)
      return this.showClock&&!this.clockError?describeGuard(this.clock?.guard):null
    },
    // A preflight cooldown can occur before the very first heartbeat.
    clockFirst(){return this.clock?.status==='waiting'&&(!this.clock.guard||this.clock.guard.status==='none')},
    clockSummary(){
      if(this.clockError||['daemon','existing'].includes(this.clock?.source))return true
      if(this.clock?.status==='waiting')return this.clockFirst
      return this.clock?.guard?.status==='eco'||!this.guardInfo?.tone
    },
    clockInfo(){return states[this.clock?.status]||states.unknown},
    clockActive(){return ['running','checked','idle'].includes(this.clock?.status)},
    clockSource(){return ({once:'单次脚本',daemon:'常驻进程',existing:'原有计划任务'})[this.clock?.source]||'未识别'},
    clockBoot(){
      const cmd=this.clock?.[this.clockMode]||''
      return cmd&&this.clockMode==='once'&&this.clockLimited?cmd+' --limited':cmd
    }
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
        if(req===this.clockRequest){
          if([401,403,419].includes(e.status))this.clock=null
          this.clockError=req.signal.aborted?'读取超时，请稍后重试。':e.message
        }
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
