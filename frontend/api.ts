export class ApiError extends Error {
  constructor(public code: string, message: string, public status: number, public details: unknown) { super(message); }
}

/** Current login from GET /api/auth/me; the CSRF token protects /api/auth/* and the creation of a document session. */
export type AuthState = {
  authenticated: boolean; csrfToken: string; expiresAt: number; expired?: boolean;
  method?: 'password' | 'eds'; role?: string; login?: string; iin?: string; bin?: string; fullName?: string; organization?: string;
};
let authCsrf = '';
let authLost: ((code: string) => void) | null = null;
export function rememberAuth(state: AuthState) { authCsrf = state.csrfToken; }
export function authToken(): string { return authCsrf; }
/** Called when any request reports that the login is missing or has ended: the app shows the login page. */
export function onAuthLost(handler: ((code: string) => void) | null) { authLost = handler; }

export async function request<T>(path: string, options: RequestInit = {}, csrf?: string): Promise<T> {
  const headers = new Headers(options.headers);
  if (csrf) headers.set('X-CSRF-Token', csrf);
  if (options.body && !(options.body instanceof FormData)) headers.set('Content-Type', 'application/json');
  const response = await fetch(path, { ...options, headers, credentials: 'same-origin' });
  const payload = await response.json();
  if (!response.ok) {
    const code=payload.error?.code ?? 'REQUEST_FAILED';
    if (response.status === 401 && ['AUTH_REQUIRED', 'AUTH_EXPIRED'].includes(code)) authLost?.(code);
    const message=code==='SESSION_REQUIRED'?'Браузер не передал cookie текущей сессии. Проверьте соединение с ней; введённые данные остаются на странице.':code==='SESSION_EXPIRED'?'Срок бездействия временной сессии истёк. Несохранённый ввод оставлен на странице.':payload.error?.message ?? 'Не удалось выполнить действие.';
    throw new ApiError(code,message,response.status,payload.error?.details);
  }
  return payload as T;
}
