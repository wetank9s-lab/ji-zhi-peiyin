import { PRODUCT_NAME } from '../domain/brand'
import type { PublicConfig,Voice } from '../domain/types'
// 离线演示配置。正式模式从服务器读取，客户端不能决定价格和权益。
export const demoConfig:PublicConfig={
 brand:PRODUCT_NAME,maxTextLength:2000,retentionDays:30,trialDays:3,trialCharacters:1000,
 inviteEnabled:false,inviteDays:3,inviteCharacters:1000,
 capabilities:{checkout:false,smsLogin:false,redeem:false},notice:'',
 plans:[
  {id:'month',name:'月度会员',months:1,priceFen:1950,originalPriceFen:3900,monthlyCharacters:20000,promotionLabel:'首购 5 折'},
  {id:'quarter',name:'季度会员',months:3,priceFen:10900,originalPriceFen:10900,monthlyCharacters:20000},
  {id:'year',name:'年度会员',months:12,priceFen:39900,originalPriceFen:39900,monthlyCharacters:20000}
 ]
}
export const demoVoices:Voice[]=[
 {id:'demo-warm',name:'温暖女声',description:'亲切自然 · 清晰讲述',icon:'mic',tone:'warm',sampleUrl:null,capabilities:{speed:true,volume:true,pitch:true}},
 {id:'demo-steady',name:'沉稳男声',description:'从容有力 · 质感旁白',icon:'audio-lines',tone:'neutral',sampleUrl:null,capabilities:{speed:true,volume:true,pitch:true}},
 {id:'demo-bright',name:'活力女声',description:'明快轻盈 · 元气表达',icon:'radio',tone:'dark',sampleUrl:null,capabilities:{speed:true,volume:true,pitch:true}}
]
