export function countCharacters(text) { return Array.from(text).length }
export function priceYuan(fen) { return (fen/100).toFixed(2).replace(/\.00$/, '').replace(/(\.\d)0$/, '$1') }
export function isExpired(expiresAt,now=Date.now()) { return Date.parse(expiresAt)<=now }
export function validatePhone(phone) { return /^1[3-9]\d{9}$/.test(phone) }
export function addDaysIso(now,days) { return new Date(now+days*86400000).toISOString() }
export function addMonthsClampedIso(iso,months) {
 const d=new Date(iso),day=d.getUTCDate();d.setUTCDate(1);d.setUTCMonth(d.getUTCMonth()+months)
 const end=new Date(Date.UTC(d.getUTCFullYear(),d.getUTCMonth()+1,0)).getUTCDate();d.setUTCDate(Math.min(day,end));return d.toISOString()
}
export function remainingFromGrants(grants,now=Date.now()) { return grants.filter(g=>Date.parse(g.expiresAt)>now).reduce((sum,g)=>sum+g.remaining,0) }
export function consumeGrants(grants,count,now=Date.now()) {
 if(!Number.isSafeInteger(count)||count<0)throw new Error('字符数量无效')
 const next=grants.map(g=>({...g})).sort((a,b)=>Date.parse(a.expiresAt)-Date.parse(b.expiresAt))
 if(remainingFromGrants(next,now)<count)throw new Error('可用字符不足')
 let left=count;for(const g of next){if(Date.parse(g.expiresAt)<=now)continue;const n=Math.min(left,g.remaining);g.remaining-=n;left-=n;if(!left)break}return next
}
