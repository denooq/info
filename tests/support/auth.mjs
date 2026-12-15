import {execFileSync} from 'node:child_process';

// Browser tests run against the local server on 8080; they sign in as the administrator without the login form.
const base='http://127.0.0.1:8080';
let token;

/** What GET /api/auth/me answers on hosts whose HTTP a test replaces completely (http://*.test). */
export const MOCK_LOGIN={authenticated:true,csrfToken:'mock-auth-csrf',expiresAt:4102444800,method:'password',role:'admin',login:'admin'};

export function authToken(){
  token??=JSON.parse(execFileSync('.local-tools/php/php.exe',['tests/support/login-session.php'],{encoding:'utf8'})).authToken;
  return token;
}

export function authCookie(value=authToken()){return {name:'customs_auth',value,url:base,httpOnly:true,sameSite:'Strict'};}

export async function newContext(browser,options={}){
  const context=await browser.newContext(options);await context.addCookies([authCookie()]);return context;
}

/**
 * A page signed in on the local server. Tests that mock all HTTP of a *.test host keep their own handlers;
 * only GET /api/auth/me there answers MOCK_LOGIN, so the app opens past the login page.
 */
export async function newPage(browser,options={}){
  const context=await newContext(browser,options);const page=await context.newPage();
  page.once('close',()=>{context.close().catch(()=>{});});
  const route=page.route.bind(page);
  page.route=(url,handler,routeOptions)=>route(url,async(request,...rest)=>{
    const target=new URL(request.request().url());
    if(target.hostname.endsWith('.test')&&target.pathname==='/api/auth/me')return request.fulfill({json:MOCK_LOGIN});
    return handler(request,...rest);
  },routeOptions);
  return page;
}
