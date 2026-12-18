/**
 * [已弃用] 旧版 /api/config 接口已下线，不再向客户端下发任何密码哈希。
 */
export async function onRequest() {
  return new Response(JSON.stringify({ error: 'Deprecated: use server-side gate.php' }), {
    status: 410,
    headers: {
      'Content-Type': 'application/json;charset=utf-8',
      'Cache-Control': 'no-store, no-cache, must-revalidate'
    }
  });
}
