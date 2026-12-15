// The part of ncalayer-js-client (sigex-kz, MIT) the login page uses; the package ships no typings of its own.
declare module 'ncalayer-js-client' {
  export class NCALayerError extends Error { canceledByUser?: boolean; }
  export class NCALayerClient {
    constructor(url?: string, allowKmdHttpApi?: boolean);
    connect(useHttpFetchForNCALayerDetection?: boolean): Promise<string>;
    basicsSignCMS(allowedStorages: string[] | null, data: string, signingParams: object, signerParams: object, locale?: string): Promise<string>;
    wsConnection: WebSocket | null;
    static get basicsStorageAll(): string[] | null;
    static get basicsCMSParamsDetached(): object;
    static get basicsSignerAuthOrg(): object;
  }
}
