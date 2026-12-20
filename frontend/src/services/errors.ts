export class ApiError extends Error {
  /**
   * @param data 服务端回传的可公开结构化信息（例如图形码核销状态），
   *             没有时为空对象；不要往里塞任何凭据或内部诊断。
   */
  constructor(message:string,public code:string,public uncertain=false,public data:Record<string,unknown>={}){super(message);this.name='ApiError'}
}
