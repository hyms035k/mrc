// 末尾のスラッシュを除去したベースパス（ローカル: '' / 本番: '/mrc'）
export const BASE_PATH = import.meta.env.BASE_URL.replace(/\/$/, '');

// 本番ビルド時は '/mrc/api'、ローカル開発時は 'http://localhost:8095/api'
export const API_BASE = import.meta.env.DEV
  ? 'http://localhost:8095/api'
  : `${BASE_PATH}/api`;

export async function apiFetch<T = any>(path: string, options: RequestInit = {}): Promise<T> {
  const res = await fetch(`${API_BASE}${path}`, {
    ...options,
    credentials: 'include', // PHPのセッションCookieを必ず送信
  });

  if (res.status === 401) {
    const loginPath = `${BASE_PATH}/login`;
    if (!window.location.pathname.startsWith(loginPath)) {
      window.location.href = loginPath;
    }
    throw new Error('Unauthorized');
  }

  const data = await res.json();
  if (!res.ok) {
    throw new Error(data.error || 'APIエラーが発生しました');
  }
  return data;
}