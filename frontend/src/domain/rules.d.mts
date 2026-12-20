export function countCharacters(text:string):number
export function priceYuan(fen:number):string
export function isExpired(expiresAt:string,now?:number):boolean
export function validatePhone(phone:string):boolean
export function addDaysIso(now:number,days:number):string
export function addMonthsClampedIso(iso:string,months:number):string
export function remainingFromGrants(grants:{remaining:number;expiresAt:string}[],now?:number):number
export function consumeGrants<T extends {remaining:number;expiresAt:string}>(grants:T[],count:number,now?:number):T[]
