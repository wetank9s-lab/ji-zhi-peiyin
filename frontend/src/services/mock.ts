import type { Api,User,Work,Order,GenerationInput } from '../domain/types'
import { demoConfig,demoVoices } from './config'
import { addDaysIso,countCharacters,isExpired,validatePhone,consumeGrants,remainingFromGrants } from '../domain/rules.mjs'
interface Grant {id:string;remaining:number;expiresAt:string}
interface Account {phone:string;user:User;grants:Grant[];works:Work[];orders:Order[];redeemed:string[];tasks:Record<string,string>}
interface DemoState {current:string;accounts:Record<string,Account>}
const KEY='peiyin-box-demo-v1',pause=()=>new Promise<void>(r=>setTimeout(r,250))
const read=():DemoState=>uni.getStorageSync(KEY)||{current:'',accounts:{}},save=(s:DemoState)=>uni.setStorageSync(KEY,s),id=()=>Date.now().toString(36)+Math.random().toString(36).slice(2,8)
function fail(m:string):never{throw new Error(m)}
function account(s:DemoState){const a=s.accounts[s.current];if(!a)fail('请先登录');a.user.remainingCharacters=remainingFromGrants(a.grants);if(!a.user.expiresAt||isExpired(a.user.expiresAt))a.user.membership='none';return a}
export const mockApi:Api={
 async config(){return demoConfig},async voices(){return demoVoices},async me(){await pause();return {...account(read()).user}},
 async captcha(){await pause();return {captchaId:'mock',image:'',expiresIn:300}},
 async sendCode(phone){if(!validatePhone(phone))fail('请输入正确的手机号');await pause();return {retryAfter:60,demoCode:'123456'}},
 async login(phone,code,_invitation,_legal){if(!validatePhone(phone)||code!=='123456')fail('演示验证码为 123456');await pause();const s=read();if(!s.accounts[phone]){const expiresAt=addDaysIso(Date.now(),demoConfig.trialDays);s.accounts[phone]={phone,user:{id:id(),phoneMasked:phone.slice(0,3)+'****'+phone.slice(-4),membership:'trial',remainingCharacters:demoConfig.trialCharacters,expiresAt,nextGrantAt:null},grants:[{id:id(),remaining:demoConfig.trialCharacters,expiresAt}],works:[],orders:[],redeemed:[],tasks:{}}}s.current=phone;save(s);return {token:'demo-'+s.accounts[phone].user.id,user:{...account(s).user}}},
 async logout(){const s=read();s.current='';save(s)},
 async grants(){await pause();const a=account(read());const items=a.grants.map((g,i)=>({id:g.id,source:i===0?'trial':'admin',sourceLabel:i===0?'注册体验':'后台发放',characters:g.remaining,used:0,remaining:isExpired(g.expiresAt)?0:g.remaining,expiresAt:g.expiresAt,startsAt:new Date().toISOString(),expired:isExpired(g.expiresAt),notStarted:false,remark:'',createdAt:new Date().toISOString()}));return {remaining:remainingFromGrants(a.grants),items}},async works(){await pause();return account(read()).works.map(w=>({...w})).reverse()},
 async work(workId){await pause();const s=read(),a=account(s),w=a.works.find(w=>w.id===workId);if(!w)fail('作品不存在');if(w.status==='queued'){w.status='running';save(s)}else if(w.status==='running'){w.status='succeeded';w.expiresAt=addDaysIso(Date.now(),demoConfig.retentionDays);save(s)}return {...w}},
 async generate(input:GenerationInput,key){await pause();const s=read(),a=account(s);if(a.tasks[key])return {...a.works.find(w=>w.id===a.tasks[key])!};const count=countCharacters(input.text);if(!input.text.trim())fail('请输入配音文案');if(count>demoConfig.maxTextLength)fail('文案超过单次长度限制');if(!demoVoices.some(v=>v.id===input.voiceId))fail('请选择可用音色');if(a.user.membership==='none')fail('会员已到期，请先开通会员');a.grants=consumeGrants(a.grants,count);const voice=demoVoices.find(v=>v.id===input.voiceId)!;const w:Work={id:id(),title:input.text.slice(0,18),text:input.text,voiceId:voice.id,voiceName:voice.name,status:'queued',createdAt:new Date().toISOString(),expiresAt:addDaysIso(Date.now(),demoConfig.retentionDays),characters:count,audioUrl:null,demo:true};a.works.push(w);a.tasks[key]=w.id;save(s);return {...w}},
 async download(workId){const w=await this.work(workId);if(isExpired(w.expiresAt))fail('作品已超过保存期');if(!w.audioUrl)fail('演示作品不含音频文件，请接入语音服务后下载');return {url:w.audioUrl,filename:w.title+'.mp3'}},
 async redeem(code){await pause();const s=read(),a=account(s);if(code.trim().toUpperCase()!=='BOX-DEMO-7')fail('演示兑换码为 BOX-DEMO-7');if(a.redeemed.includes('BOX-DEMO-7'))fail('此账号已使用该演示兑换码');const expiresAt=addDaysIso(Date.now(),7);a.grants.push({id:id(),remaining:1000,expiresAt});a.redeemed.push('BOX-DEMO-7');a.user.membership='trial';if(!a.user.expiresAt||expiresAt>a.user.expiresAt)a.user.expiresAt=expiresAt;account(s);save(s);return {...a.user}},
 async voiceTags(){return []},
 async orders(){await pause();return account(read()).orders},async checkout(){fail('演示模式不创建付费订单、不发起付款')},async quote(){fail('演示模式不提供付费报价')},
 // 演示模式一律不产生任何付款材料，也不伪造订单状态
 async repay(){return fail('演示模式不发起付款')},async queryOrder(){return fail('演示模式不查询支付状态')},async order(){return fail('演示模式不提供订单详情')},
 // 演示模式不伪造邀请进度：所有数字归零，活动标记为关闭。
 // 宁可让界面显示「暂未开放」，也不能给运营/用户看到假的邀请数据。
 async invites(){
   account(read())
   return {
     enabled:false,window:{open:false,reason:'disabled'},code:'DEMOONLY',config:null,
     summary:{invited:0,grantedCount:0,pendingCount:0,failedCount:0,rejectedCount:0,
       totalDays:0,totalCharacters:0,todayUsed:0,monthUsed:0,dailyLimit:0,monthlyLimit:0},
     records:[],page:1,size:10,total:0,
     packages:[],packageStats:{pending:0,active:0,exhausted:0,expired:0,total:0},
   }
 },
 async inviteLanding(){return {valid:false,reason:'unavailable',attrId:0,window:{open:false,reason:'disabled'},config:null}},
 async inviteBind(){return fail('演示模式不绑定邀请关系')},
 // 演示模式不伪造音乐库、不上传文件：功能按「未开放」处理，前端据此隐藏入口
 async musicLibrary(){return {enabled:false,reason:'演示模式不提供背景音乐',categories:[],music:[],mine:[],levels:[],uploadEnabled:false,maxMb:10,maxMinutes:10,defaultLevel:2}},
 async myMusic(){return []},
 async uploadMusic(){return fail('演示模式不支持上传音乐')}
}
