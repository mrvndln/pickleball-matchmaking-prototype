export class ApiError extends Error {
  constructor(message: string, public readonly status: number) {
    super(message);
    this.name = "ApiError";
  }
}

export async function apiRequest<T>(path: string, init: RequestInit = {}): Promise<T> {
  const response = await fetch(`/api/backend/v1/${path}`, {
    ...init,
    cache: "no-store",
    headers: {
      Accept: "application/json",
      ...(init.body ? { "Content-Type": "application/json" } : {}),
      ...init.headers,
    },
  });
  const body: unknown = response.status === 204 ? null : await response.json();

  if (!response.ok) {
    const data = body as { message?: string; errors?: Record<string, string[]> } | null;
    const validationMessage = data?.errors
      ? Object.values(data.errors).flat()[0]
      : undefined;
    if (response.status === 401 && typeof window !== "undefined") {
      window.dispatchEvent(new Event("court-flow-auth-expired"));
    }
    throw new ApiError(validationMessage ?? data?.message ?? "The request failed.", response.status);
  }

  return body as T;
}
