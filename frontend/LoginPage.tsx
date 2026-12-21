import {useState,type FormEvent} from 'react';
import {request,type AuthState} from './api';
import {signInWithEds} from './eds';
import {Notification} from './Notification';
import brandLogo from './brand/DTai-blue-ai.svg';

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
  return <div className="login-page">
    <div className="login-glow login-glow-a" aria-hidden="true"/><div className="login-glow login-glow-b" aria-hidden="true"/><div className="login-glow login-glow-c" aria-hidden="true"/>
    <section className="login-card" aria-labelledby="login-heading">
    <img className="login-logo" src={brandLogo} alt="DTai" width="150" height="62"/>
    <h1 id="login-heading">Вход в систему</h1>
    <p className="login-subtitle">{admin?'Вход для администратора':'Войдите с ЭЦП вашей организации'}</p>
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
        <button type="button" className="primary" disabled={busy} onClick={()=>void run(()=>signInWithEds(auth.csrfToken))}><KeyIcon/>{busy?'Ожидаем подпись…':'Войти с помощью ЭЦП'}</button>
        <p className="login-hint"><InfoIcon/><span>Нужна ЭЦП юридического лица (ключ организации) и запущенный NCALayer.</span></p>
      </div>}
    <div className="login-or" aria-hidden="true"><span/>или<span/></div>
    <button type="button" className="login-switch" aria-pressed={admin} disabled={busy} onClick={toggle}>{admin?'Войти с помощью ЭЦП':'Для администратора'}</button>
  </section>
  <p className="login-footer">© DTai, {new Date().getFullYear()}</p>
  </div>;
}

/** Key on the EDS button. */
function KeyIcon() {
  return <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
    <circle cx="7.5" cy="15.5" r="4.5"/><path d="M10.7 12.3 20 3M16 7l3 3M18.5 4.5l2 2"/></svg>;
}

/** «i» of the NCALayer hint. */
function InfoIcon() {
  return <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden="true">
    <circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg>;
}

/** Eye inside the password field; crossed out while the password is shown. */
function EyeIcon({crossed}:{crossed:boolean}) {
  return <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
    <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>{crossed&&<path d="M4 4l16 16"/>}</svg>;
}
