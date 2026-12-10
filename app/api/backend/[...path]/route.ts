import { cookies } from "next/headers";
import { NextRequest, NextResponse } from "next/server";

const authCookie = "court_flow_api_token";
const tokenLifetimeSeconds = 8 * 60 * 60;

async function proxy(request: NextRequest, context: { params: Promise<{ path: string[] }> }) {
  const { path } = await context.params;
  const apiRoot = (process.env.LARAVEL_API_URL ?? "http://127.0.0.1:8000").replace(/\/+$/, "");
  const target = `${apiRoot}/api/${path.map(encodeURIComponent).join("/")}${request.nextUrl.search}`;
  const cookieStore = await cookies();
  const token = cookieStore.get(authCookie)?.value;
  const headers = new Headers({ Accept: "application/json" });
  if (token) headers.set("Authorization", `Bearer ${token}`);

  const contentType = request.headers.get("content-type");
  if (contentType) headers.set("Content-Type", contentType);

  let upstream: Response;
  try {
    upstream = await fetch(target, {
      method: request.method,
      headers,
      body: ["GET", "HEAD"].includes(request.method) ? undefined : await request.text(),
      cache: "no-store",
    });
  } catch {
    return NextResponse.json({ message: "The API server is unavailable." }, { status: 502 });
  }

  const upstreamContentType = upstream.headers.get("content-type") ?? "";
  if (upstream.ok && upstreamContentType.includes("text/csv")) {
    const responseHeaders = new Headers({
      "Content-Type": upstreamContentType,
      "Cache-Control": "no-store",
    });
    const disposition = upstream.headers.get("content-disposition");
    if (disposition) responseHeaders.set("Content-Disposition", disposition);
    return new NextResponse(upstream.body, { status: upstream.status, headers: responseHeaders });
  }

  const rawBody = await upstream.text();
  let body: Record<string, unknown> | string = "";
  if (rawBody) {
    try {
      body = JSON.parse(rawBody) as Record<string, unknown>;
    } catch {
      body = rawBody;
    }
  }

  const isAuthRequest = path[0] === "v1" && ["login", "register"].includes(path[1] ?? "");
  let tokenToSet: string | undefined;
  if (isAuthRequest && upstream.ok && typeof body === "object" && typeof body.token === "string") {
    tokenToSet = body.token;
    delete body.token;
  }

  const response = NextResponse.json(
    typeof body === "string" ? { message: body } : body,
    { status: upstream.status },
  );
  if (tokenToSet) {
    response.cookies.set(authCookie, tokenToSet, {
      httpOnly: true,
      secure: process.env.NODE_ENV === "production",
      sameSite: "lax",
      maxAge: tokenLifetimeSeconds,
      path: "/",
    });
  }
  if (upstream.status === 401 || (path[0] === "v1" && path[1] === "logout")) {
    response.cookies.delete(authCookie);
  }
  return response;
}

export const GET = proxy;
export const POST = proxy;
export const PATCH = proxy;
export const DELETE = proxy;
