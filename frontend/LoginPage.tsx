import {useState,type FormEvent} from 'react';
import {request,type AuthState} from './api';
import {signInWithEds} from './eds';
import {Notification} from './Notification';

type Props={auth:AuthState;notice?:string;onLogin:(state:AuthState)=>void};

/** Login page: EDS of a legal entity through NCALayer, or the administrator login and password. */
export function LoginPage({auth,notice,onLogin}:Props) {
  const [admin,setAdmin]=useState(false);const [busy,setBusy]=useState(false);const [error,setError]=useState('');
  const [login,setLogin]=useState('');const [password,setPassword]=useState('');const [shown,setShown]=useState(false);
  async function run(action:()=>Promise<AuthState>) {
    if(busy)return;setBusy(true);setError('');
    try{onLogin(await action());}catch(e){setError((e as Error).message);}finally{setBusy(false);}
  }
  function submit(event:FormEvent) {
    event.preventDefault();
    void run(()=>request<AuthState>('/api/auth/login',{method:'POST',body:JSON.stringify({login,password})},auth.csrfToken));
  }
  function toggle(){setAdmin(value=>!value);setError('');}
  return <div className="login-page"><section className="login-card" aria-labelledby="login-heading">
    <div className="login-logo" aria-hidden="true"><svg viewBox="0 0 32 32" width="40" height="40" fill="none" stroke="currentColor" strokeWidth="2" strokeLinejoin="round"><path d="M8 3h11l6 6v20H8z"/><path d="M19 3v6h6M12 16h9M12 21h9"/></svg></div>
    <p className="login-product">Подготовка декларации</p>
    <h1 id="login-heading">Вход в систему</h1>
    {notice&&!error&&<Notification kind="warning" id={`login-notice|${notice}`}>{notice}</Notification>}
    {error&&<Notification kind="error" className="login-error" id={`login|${error}`}>{error}</Notification>}
    {admin
      ?<form className="login-form" onSubmit={submit}>
        <label>Логин<input name="login" aria-label="Логин" autoComplete="username" value={login} onChange={e=>setLogin(e.target.value)} required disabled={busy}/></label>
        <label>Пароль<span className="password-field"><input name="password" aria-label="Пароль" type={shown?'text':'password'} autoComplete="current-password" value={password} onChange={e=>setPassword(e.target.value)} required disabled={busy}/>
          <button type="button" className="password-toggle" aria-label={shown?'Скрыть пароль':'Показать пароль'} title={shown?'Скрыть пароль':'Показать пароль'} aria-pressed={shown} onClick={()=>setShown(value=>!value)}><EyeIcon crossed={shown}/></button></span></label>
        <button type="submit" className="primary" disabled={busy}>Войти</button>
      </form>
      :<div className="login-form">
        <button type="button" className="primary" disabled={busy} onClick={()=>void run(()=>signInWithEds(auth.csrfToken))}>{busy?'Ожидаем подпись…':'Войти с помощью ЭЦП'}</button>
        <p className="login-hint">Нужна ЭЦП юридического лица (ключ организации) и запущенный NCALayer.</p>
      </div>}
    <button type="button" className="login-switch" aria-pressed={admin} disabled={busy} onClick={toggle}>{admin?'Войти с помощью ЭЦП':'Для администратора'}</button>
  </section></div>;
}

/** Eye inside the password field; crossed out while the password is shown. */
function EyeIcon({crossed}:{crossed:boolean}) {
  return <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
    <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>{crossed&&<path d="M4 4l16 16"/>}</svg>;
}
