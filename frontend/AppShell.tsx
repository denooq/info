import {useEffect,useState,type ReactNode} from 'react';
import {TABS,type Tab,type TabState} from './tabs';
import {formatElapsed} from './recognition';
import type {AuthState} from './api';
import {useConfirm} from './Modal';

export type View='declarations'|'dt40';
export type Overlay={label:string;details?:string;note?:string;startedAt:number};

type MenuProps={user:AuthState;onLogout:()=>void;collapsed:boolean;view:View;onToggle:()=>void;onDeclarations:()=>void;onDt40:()=>void;onReset?:()=>void;resetDisabled?:boolean};

/** Declaration kinds that are planned but not built yet: shown in the menu and on the declarations screen as "В работе". */
export const PLANNED_KINDS=[
  {code:'ЭК 10',title:'Экспорт',description:'Вывоз товаров за пределы ЕАЭС',icon:'export'},
  {code:'ТТ 80',title:'Таможенный транзит',description:'Перевозка товаров под таможенным контролем',icon:'transit'},
  {code:'ИМ 70',title:'Таможенный склад',description:'Хранение товаров под таможенным контролем',icon:'warehouse'},
  {code:'ИМ 53',title:'Временный ввоз',description:'Временное использование товаров на таможенной территории',icon:'temporary'},
  {code:'ИМ 78',title:'Свободная таможенная зона',description:'Размещение и использование товаров в СЭЗ',icon:'zone'},
] as const;

/** Line icons of the menu (16×16, current colour). */
const ICONS:Record<string,ReactNode>={
  declaration:<><path d="M4 1.5h5.5L13 5v9.5H4z"/><path d="M9.5 1.5V5H13M6.5 8.5h4M6.5 11h4"/></>,
  import:<><path d="M2 8h8M7 5l3 3-3 3"/><path d="M10 2.5h3.5v11H10"/></>,
  export:<><path d="M6 8h8M11 5l3 3-3 3"/><path d="M6 2.5H2.5v11H6"/></>,
  transit:<><path d="M1.5 4h8v7h-8zM9.5 6.5h3l2 2.5V11h-5"/><circle cx="4.5" cy="12" r="1.3"/><circle cx="12" cy="12" r="1.3"/></>,
  warehouse:<><path d="M1.5 6.5 8 2.5l6.5 4v7.5h-13z"/><path d="M5 14V9h6v5M5 11.5h6"/></>,
  temporary:<><circle cx="8" cy="8" r="6"/><path d="M8 4.5V8l2.5 1.5"/></>,
  zone:<><path d="M2.5 2.5h11v11h-11z" strokeDasharray="2 1.5"/><path d="M5.5 8h5M8 5.5v5"/></>,
  reset:<><path d="M3 8a5 5 0 1 0 1.5-3.5"/><path d="M3 2v3h3"/></>,
  logout:<><path d="M6 2.5H2.5v11H6"/><path d="M6 8h8M11 5l3 3-3 3"/></>,
  collapse:<path d="M10 3.5 5.5 8l4.5 4.5"/>,
  expand:<path d="M6 3.5 10.5 8 6 12.5"/>,
  arrow:<path d="M3 8h10M9 4l4 4-4 4"/>,
  plus:<path d="M8 3v10M3 8h10"/>,
  lock:<><path d="M4 7.5h8v6H4z"/><path d="M5.5 7.5V5a2.5 2.5 0 0 1 5 0v2.5"/></>,
};
export function MenuIcon({name}:{name:string}) {
  return <svg className="menu-svg" viewBox="0 0 16 16" width="16" height="16" fill="none" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">{ICONS[name]}</svg>;
}

export const NEW_DT40_CONFIRM={title:'Начать новую ДТ40?',body:'Текущий черновик — загруженные документы и все введённые данные — будет удалён.',confirm:'Начать новую',danger:true};
export const RESET_CONFIRM={title:'Сбросить сессию?',body:'Загруженные документы и все введённые данные будут удалены, начнётся новая декларация.',confirm:'Сбросить',danger:true};

/** Left menu: user block on top, "Декларация" with the nested kinds, "Сбросить сессию" and "Выйти" at the bottom; collapses into a narrow rail. */
export function SideMenu({user,onLogout,collapsed,view,onToggle,onDeclarations,onDt40,onReset,resetDisabled}:MenuProps) {
  const [modal,confirm]=useConfirm();
  const reset=()=>void (async()=>{if(onReset&&await confirm(RESET_CONFIRM))onReset();})();
  const {name,caption}=userLines(user);
  return <aside className={`side-menu${collapsed?' collapsed':''}`} aria-label="Меню">{modal}
    <div className="menu-user"><span className="avatar" aria-hidden="true" title={collapsed?`${name} · ${caption}`:undefined}>{name.charAt(0).toUpperCase()}</span>{!collapsed&&<div className="menu-user-text"><b>{name}</b><small>{caption}</small></div>}
      {!collapsed&&<button type="button" className="menu-toggle" aria-label="Свернуть меню" onClick={onToggle}><MenuIcon name="collapse"/></button>}</div>
    {collapsed
      ?<nav className="menu-rail" aria-label="Разделы"><button type="button" className={`rail-item${view==='dt40'?' active':''}`} aria-label="ДТ40" title="ДТ40" onClick={onDt40}><MenuIcon name="import"/></button>
        {onReset&&<button type="button" className="rail-item rail-reset" aria-label="Сбросить сессию" title="Сбросить сессию" disabled={resetDisabled} onClick={reset}><MenuIcon name="reset"/></button>}
        <button type="button" className="rail-item rail-logout" aria-label="Выйти" title="Выйти" onClick={onLogout}><MenuIcon name="logout"/></button></nav>
      :<nav className="menu-items" aria-label="Разделы"><p className="menu-label">Документы</p>
        <button type="button" className={`menu-item${view==='declarations'?' current':''}`} aria-current={view==='declarations'?'page':undefined} onClick={onDeclarations}><MenuIcon name="declaration"/>Декларация</button>
        <button type="button" className={`menu-sub${view==='dt40'?' current':''}`} aria-current={view==='dt40'?'page':undefined} onClick={onDt40}><MenuIcon name="import"/>ДТ40</button>
        {PLANNED_KINDS.map(kind=><button key={kind.code} type="button" className="menu-sub planned" disabled aria-label={`${kind.code} — в работе`}><MenuIcon name={kind.icon}/>{kind.code}<span className="in-progress">В работе</span></button>)}
        <div className="menu-bottom">{onReset&&<button type="button" className="menu-item menu-reset" disabled={resetDisabled} onClick={reset}><MenuIcon name="reset"/>Сбросить сессию</button>}
        <button type="button" className="menu-item menu-logout" onClick={onLogout}><MenuIcon name="logout"/>Выйти</button></div></nav>}
    {collapsed&&<button type="button" className="menu-toggle expand" aria-label="Развернуть меню" onClick={onToggle}><MenuIcon name="expand"/></button>}
  </aside>;
}

/** Header lines of the user block: full name and organization for EDS, login and "Администратор" for the administrator. */
export function userLines(user:AuthState):{name:string;caption:string} {
  if(user.method==='eds')return {name:user.fullName||'Пользователь',caption:user.organization||''};
  return {name:user.login||'admin',caption:'Администратор'};
}

/** Screen of declaration kinds: frosted tiles of one size, three per row; DT40 opens, the other kinds are in progress. */
export function DeclarationsScreen({onOpen,onCreate,busy}:{onOpen:()=>void;onCreate:()=>void;busy?:boolean}) {
  return <section className="declarations-screen" aria-labelledby="declarations-heading">
    <header className="declarations-head"><div><h1 id="declarations-heading">Декларация</h1><p>Выберите таможенную процедуру, чтобы начать оформление</p></div>
      <button type="button" className="primary new-dt40" disabled={busy} onClick={onCreate}><MenuIcon name="plus"/>Новая ДТ40</button></header>
    <div className="declaration-tiles">
      <article className="declaration-tile available" aria-labelledby="tile-dt40"><div className="tile-top"><span className="tile-icon"><MenuIcon name="import"/></span><span className="tile-badge">Доступно</span></div>
        <div className="tile-text"><small>ДТ40 · Импорт</small><h2 id="tile-dt40">Выпуск для внутреннего потребления</h2></div>
        <button type="button" className="primary" onClick={onOpen}>Открыть<MenuIcon name="arrow"/></button></article>
      {PLANNED_KINDS.map(kind=><article key={kind.code} className="declaration-tile planned" aria-label={`${kind.code} · ${kind.title}`}><div className="tile-top"><span className="tile-icon"><MenuIcon name={kind.icon}/></span><span className="in-progress">В работе</span></div>
        <div className="tile-text"><small>{kind.code} · {kind.title}</small><h2>{kind.description}</h2></div>
        <button type="button" className="tile-soon" disabled>Скоро появится</button></article>)}
    </div>
  </section>;
}

/** "Декларация ДТ40 · черновик от 11.12.2026": the session start date in Kazakhstan time (as the declaration date). */
export function draftTitle(createdAt:number):string {
  const parts=new Intl.DateTimeFormat('ru-RU',{timeZone:'Asia/Qyzylorda',day:'2-digit',month:'2-digit',year:'numeric'}).format(new Date(createdAt*1000));
  return `Декларация ДТ40 · черновик от ${parts}`;
}

/** Tabs of equal width in a frosted bar: the active one is a blue pill; green when complete, orange while data is missing, grey with a lock when locked. */
export function TabBar({active,states,reasons={},onSelect}:{active:Tab;states:Record<Tab,TabState>;reasons?:Partial<Record<Tab,string>>;onSelect:(tab:Tab)=>void}) {
  return <div className="dt-tabs" role="tablist" aria-label="Этапы ДТ40">{TABS.map(tab=><button key={tab.id} type="button" role="tab" id={`tab-${tab.id}`}
    className={`dt-tab ${states[tab.id]}${active===tab.id?' active':''}`} aria-selected={active===tab.id} data-state={states[tab.id]}
    disabled={states[tab.id]==='locked'} title={states[tab.id]==='locked'?reasons[tab.id]:undefined} onClick={()=>onSelect(tab.id)}>{states[tab.id]==='locked'&&<MenuIcon name="lock"/>}{tab.label}</button>)}</div>;
}

/** Full-screen preloader: dimmed, blurred background, spinner, operation, elapsed seconds, details and a retry note. */
export function Preloader({overlay}:{overlay:Overlay}) {
  const [now,setNow]=useState(()=>Date.now());
  useEffect(()=>{const timer=window.setInterval(()=>setNow(Date.now()),1000);return()=>window.clearInterval(timer);},[]);
  return <div className="preloader" role="status" aria-live="polite"><div className="preloader-body"><span className="preloader-spinner" aria-hidden="true"/>
    <b>{overlay.label}</b><span className="preloader-time">{formatElapsed(now-overlay.startedAt)}</span>{overlay.details&&<small>{overlay.details}</small>}{overlay.note&&<small className="preloader-note">{overlay.note}</small>}</div></div>;
}

/** Content under the preloader is inert: it cannot be focused or clicked. */
export function Blockable({blocked,children}:{blocked:boolean;children:ReactNode}) {
  return <div className="app-content" inert={blocked} aria-hidden={blocked||undefined}>{children}</div>;
}
