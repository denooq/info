import {NCALayerClient} from 'ncalayer-js-client';
import {request,type AuthState} from './api';

const NCALAYER='wss://127.0.0.1:13579';

/**
 * EDS login: the server issues a one-time request, NCALayer signs it with the organization's key (detached CMS),
 * the server verifies the signature and the certificate. The key and its password never leave NCALayer.
 */
export async function signInWithEds(csrf:string):Promise<AuthState> {
  const challenge=await request<{challengeId:string;data:string;expiresAt:number}>('/api/auth/eds/challenge',{method:'POST',body:'{}'},csrf);
  // The KAZTOKEN HTTP API is off: the page talks to NCALayer only (CSP connect-src).
  const client=new NCALayerClient(NCALAYER,false);
  try {await client.connect();}
  catch {throw new Error('Не удалось подключиться к NCALayer. Запустите NCALayer и повторите вход');}
  let cms:string;
  try {
    cms=await client.basicsSignCMS(NCALayerClient.basicsStorageAll,challenge.data,NCALayerClient.basicsCMSParamsDetached,NCALayerClient.basicsSignerAuthOrg);
  } catch(error) {
    if((error as {canceledByUser?:boolean}).canceledByUser)throw new Error('Подписание отменено');
    throw new Error('NCALayer не смог подписать запрос. Выберите ключ организации и повторите вход');
  } finally {client.wsConnection?.close();}
  return request<AuthState>('/api/auth/eds/login',{method:'POST',body:JSON.stringify({challengeId:challenge.challengeId,cms})},csrf);
}
