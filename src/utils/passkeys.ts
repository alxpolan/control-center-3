import axios from "axios";

export interface Passkey {
  id: number;
  name: string;
  created_at: number;
  last_used_at: number | null;
}

function toBytes(value: string): Uint8Array {
  const base64 = value.replace(/-/g, "+").replace(/_/g, "/");
  return Uint8Array.from(atob(base64), (char) => char.charCodeAt(0));
}

function toBase64Url(buffer: ArrayBuffer): string {
  let binary = "";
  new Uint8Array(buffer).forEach((byte) => {
    binary += String.fromCharCode(byte);
  });
  return btoa(binary).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
}

export function passkeysSupported(): boolean {
  return (
    typeof window.PublicKeyCredential === "function" &&
    typeof window.AuthenticatorAttestationResponse?.prototype.getPublicKey === "function"
  );
}

export function passkeyErrorMessage(error: any): string {
  if (error?.name === "NotAllowedError" || error?.name === "AbortError") return "";
  if (error?.name === "InvalidStateError") return "This device already has a passkey for your account.";
  if (error?.response) return error.response.data?.error || "Something went wrong. Please try again.";
  if (error?.isAxiosError) return "Cannot connect to server";
  return "This device could not use a passkey. Please try again.";
}

export async function signInWithPasskey(): Promise<{ token: string; assigned_project?: string }> {
  const { options } = (await axios.post("v2/auth/passkey/options", {})).data;
  const credential = (await navigator.credentials.get({
    publicKey: { ...options, challenge: toBytes(options.challenge) },
  })) as PublicKeyCredential;
  const response = credential.response as AuthenticatorAssertionResponse;

  const result = await axios.post("v2/auth/passkey/login", {
    id: toBase64Url(credential.rawId),
    clientDataJSON: toBase64Url(response.clientDataJSON),
    authenticatorData: toBase64Url(response.authenticatorData),
    signature: toBase64Url(response.signature),
    userHandle: response.userHandle ? toBase64Url(response.userHandle) : "",
  });
  return result.data;
}

export async function listPasskeys(): Promise<Passkey[]> {
  return (await axios.get("v2/passkeys")).data.passkeys;
}

export async function addPasskey(name: string, password: string): Promise<Passkey> {
  const { options } = (await axios.post("v2/passkeys/options", { password })).data;
  const credential = (await navigator.credentials.create({
    publicKey: {
      ...options,
      challenge: toBytes(options.challenge),
      user: { ...options.user, id: toBytes(options.user.id) },
      excludeCredentials: options.excludeCredentials.map((item: any) => ({ ...item, id: toBytes(item.id) })),
    },
  })) as PublicKeyCredential;
  const response = credential.response as AuthenticatorAttestationResponse;
  const publicKey = response.getPublicKey();
  if (!publicKey) throw new Error("Unsupported key type");

  const result = await axios.post("v2/passkeys", {
    name,
    clientDataJSON: toBase64Url(response.clientDataJSON),
    authenticatorData: toBase64Url(response.getAuthenticatorData()),
    publicKey: toBase64Url(publicKey),
    userHandle: options.user.id,
    transports: response.getTransports(),
  });
  return result.data.passkey;
}

export async function deletePasskey(id: number): Promise<void> {
  await axios.delete(`v2/passkeys/${id}`);
}
