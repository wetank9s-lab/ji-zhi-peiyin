import {reactive} from 'vue'
import {api,registerUnauthorizedHandler} from '../services/api'
import {session} from '../services/session'
import {detectTerminal} from '../services/platform'
import {ApiError} from '../services/errors'
import type {PublicConfig,Voice,User,VoiceTag,GrantDetail,MusicSelection} from '../domain/types'
/**
 * 背景音乐选择是「配音参数」的一部分，跟 voiceId/speed 一样存在 store 里，
 * 切到音色页再回来不会丢；未选时 source='none'（独立关闭状态），不是音量第 0 级。
 */
const state=reactive({config:null as PublicConfig|null,voices:[] as Voice[],voiceTags:[] as VoiceTag[],user:null as User|null,loading:false,error:'',tab:'create',text:'',voiceId:'',speed:1,volume:1,pitch:0,music:null as MusicSelection|null})
let pending:Promise<void>|null=null
async function initialize(){if(pending)return pending;pending=(async()=>{state.loading=true;state.error='';try{const [config,voices,tags]=await Promise.all([api.config(detectTerminal()),api.voices(),api.voiceTags().catch(()=>[])]);state.config=config;state.voices=voices;state.voiceTags=tags;if(!state.voiceId||!voices.some(v=>v.id===state.voiceId))state.voiceId=voices[0]?.id||'';if(session.get())await refreshUser()}catch(e){state.error=message(e)}finally{state.loading=false;pending=null}})();return pending}
async function refreshUser(){if(!session.get()){state.user=null;return}try{state.user=await api.me()}catch(e){state.user=null;if(!(e instanceof ApiError&&e.code==='UNAUTHORIZED'))throw e}}
// 轻量刷新配置：后台发布协议后，前端重新拉一次就能更新登录状态，不需要重新部署。
// 失败时保留旧配置，不把页面打成错误态。
async function refreshConfig(){try{const config=await api.config(detectTerminal());state.config=config;return config}catch{return state.config}}
function message(e:unknown){return e instanceof Error?e.message:'操作失败，请稍后重试'}
function currentPage(){const pages=getCurrentPages();const page=pages[pages.length-1] as unknown as {route?:string}|undefined;return page&&page.route?'/'+page.route:''}
// 未登录跳登录页，并把来源页带过去，登录成功后可回到原页面
function requireLogin(redirect?:string){if(state.user)return true;const here=currentPage();if(here==='/pages/login/index')return false;const target=redirect||here;uni.navigateTo({url:'/pages/login/index'+(target?'?redirect='+target:'')});return false}
async function logout(){try{await api.logout()}finally{session.clear();state.user=null}}
registerUnauthorizedHandler(()=>state.user=null)
export const store={state,initialize,refreshConfig,refreshUser,requireLogin,logout,message}
