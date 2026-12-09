// The Solana account (Privy embedded Solana wallet), docs/PORTAL.md. Shared by the Portal, Islands and FUB pages.
//
// Privy's headless (whitelabel) hooks run inside a hidden React root and are exposed to the Alpine pages through a small
// bridge object. Sign-up = Privy's email login: email -> sendCode -> loginWithCode (the 6-digit code is typed in OUR
// page) -> createWallet (Solana). Nothing else is required. Passkeys are OPTIONAL: linkWithPasskey after sign-up
// ("Add Face ID for faster sign-in") and loginWithPasskey for holders who added one. OAuth (Google, Apple, ...) is wired
// here (loginWithOAuth / completeOAuth) but only offered when the site lists it in PORTAL_PRIVY_LOGIN_METHODS.
//
// The pages only ever ask this wallet to SIGN: the SOL deposit of a crossing (Portal), wallet sign-in messages and
// islands / FUB transactions. The page never sees a key. Only the public App ID reaches the browser.
import React, { useEffect, useRef } from "react";
import { createRoot } from "react-dom/client";
import { PrivyProvider, usePrivy, useLoginWithEmail, useLoginWithOAuth, useLoginWithPasskey, useLinkWithPasskey, useLogout } from "@privy-io/react-auth";
import { useWallets, useCreateWallet, useSignTransaction, useSignMessage, useExportWallet, useFundWallet } from "@privy-io/react-auth/solana";
import { createSolanaRpc, createSolanaRpcSubscriptions } from "@solana/kit";

const CHAINS = {
  devnet: { id: "solana:devnet", http: "https://api.devnet.solana.com", ws: "wss://api.devnet.solana.com" },
  testnet: { id: "solana:testnet", http: "https://api.testnet.solana.com", ws: "wss://api.testnet.solana.com" },
  "mainnet-beta": { id: "solana:mainnet", http: "https://api.mainnet-beta.solana.com", ws: "wss://api.mainnet-beta.solana.com" },
};
const ALLOWED_METHODS = ["email", "google", "apple", "discord", "twitter"];
const OAUTH_PARAMS = ["privy_oauth_code", "privy_oauth_state", "privy_oauth_provider"];

function Bridge({ bridge }) {
  const privy = usePrivy();
  const email = useLoginWithEmail();
  const oauth = useLoginWithOAuth();
  const passkeyLogin = useLoginWithPasskey();
  const passkeyLink = useLinkWithPasskey();
  const { logout } = useLogout();
  const sol = useWallets();
  const { createWallet } = useCreateWallet();
  const { signTransaction } = useSignTransaction();
  const { signMessage } = useSignMessage();
  const { exportWallet } = useExportWallet();
  const { fundWallet } = useFundWallet();
  const ref = useRef(bridge);
  ref.current.state = {
    ready: privy.ready,
    authenticated: privy.authenticated,
    user: privy.user,
    walletsReady: sol.ready,
    wallets: sol.wallets,
    emailState: email.state,
    oauthState: oauth.state,
    passkeyLoginState: passkeyLogin.state,
    passkeyLinkState: passkeyLink.state,
  };
  ref.current.api = {
    sendCode: email.sendCode,
    loginWithCode: email.loginWithCode,
    initOAuth: oauth.initOAuth,
    loginWithPasskey: passkeyLogin.loginWithPasskey,
    linkWithPasskey: passkeyLink.linkWithPasskey,
    createWallet,
    signTransaction,
    signMessage,
    exportWallet,
    fundWallet,
    logout,
  };
  useEffect(() => {
    ref.current.emit();
  });
  return null;
}

/** A short, safe summary of the SDK state for error details and console logs (no tokens, no user ids). */
function summary(s) {
  return {
    ready: !!s.ready,
    authenticated: !!s.authenticated,
    linked: (s.user?.linkedAccounts ?? []).map((a) => a.type + (a.chainType ? `:${a.chainType}` : "")),
    walletsReady: !!s.walletsReady,
    wallets: (s.wallets ?? []).length,
    email: s.emailState?.status,
    oauth: s.oauthState?.status,
    passkeyLogin: s.passkeyLoginState?.status,
    passkeyLink: s.passkeyLinkState?.status,
  };
}

/**
 * @param cfg.appId         Privy App ID (public)
 * @param cfg.clientId      optional Privy app client id (public)
 * @param cfg.cluster       devnet | testnet | mainnet-beta (the cluster of the page's service)
 * @param cfg.loginMethods  subset of email, google, apple, discord, twitter (PORTAL_PRIVY_LOGIN_METHODS); default email
 */
export function createPrivyProvider(cfg) {
  const chain = CHAINS[cfg.cluster] || CHAINS.devnet;
  const methods = (Array.isArray(cfg.loginMethods) ? cfg.loginMethods : ["email"]).filter((m) => ALLOWED_METHODS.includes(m));
  const loginMethods = [...(methods.length ? methods : ["email"]), "passkey"];
  const bridge = {
    state: {},
    api: {},
    listeners: new Set(),
    emit() {
      for (const f of [...this.listeners]) f(this.state);
    },
  };
  // wait until predicate(state) is true (state updates arrive through React renders). `fail(state)` may return an
  // error to stop waiting early (e.g. the OAuth flow reports an error).
  const waitFor = (pred, ms, what, fail) =>
    new Promise((resolve, reject) => {
      const check = (s) => {
        if (pred(s)) return { ok: s };
        const err = fail && fail(s);
        return err ? { err } : null;
      };
      const first = check(bridge.state);
      if (first) return first.ok ? resolve(first.ok) : reject(first.err);
      const t = setTimeout(() => {
        bridge.listeners.delete(f);
        const err = Error(`${what}: timed out after ${Math.round(ms / 1000)} s`);
        err.name = "PrivyTimeout";
        err.state = summary(bridge.state);
        reject(err);
      }, ms);
      const f = (s) => {
        const r = check(s);
        if (!r) return;
        clearTimeout(t);
        bridge.listeners.delete(f);
        r.ok ? resolve(r.ok) : reject(r.err);
      };
      bridge.listeners.add(f);
    });
  // every SDK error leaves this module tagged with the step it came from and the SDK state at that moment
  const tag = (step, e) => {
    const err = e instanceof Error ? e : Error(String(e));
    if (!err.step) err.step = step;
    if (!err.state) err.state = summary(bridge.state);
    return err;
  };
  const step = async (name, fn) => {
    try {
      return await fn();
    } catch (e) {
      throw tag(name, e);
    }
  };

  const embeddedSolana = (user) =>
    (user?.linkedAccounts ?? []).find((a) => a.type === "wallet" && a.chainType === "solana" && (a.walletClientType === "privy" || a.connectorType === "embedded"));
  const passkeys = (user) => (user?.linkedAccounts ?? []).filter((a) => a.type === "passkey");
  const emailOf = (user) => {
    const accounts = user?.linkedAccounts ?? [];
    const em = accounts.find((a) => a.type === "email");
    if (em) return em.address;
    const social = accounts.find((a) => /_oauth$/.test(a.type) && (a.email || a.username));
    return social ? social.email || social.username : user?.email?.address ?? "";
  };
  const sessionOf = (s) => {
    if (!s.authenticated) return null;
    const w = embeddedSolana(s.user);
    return { userId: s.user?.id, email: emailOf(s.user), address: w?.address ?? null, passkeys: passkeys(s.user).length };
  };
  const connected = (addr) => bridge.state.wallets?.find((w) => w.address === addr) || null;
  /** The connected embedded wallet (waits a little: the connection follows the login by a moment). */
  const signer = async () => {
    const addr = embeddedSolana(bridge.state.user)?.address;
    if (!addr) throw tag("sign", Error("No Solana account is signed in"));
    if (connected(addr)) return connected(addr);
    await waitFor(() => !!connected(addr), 30_000, "Privy wallet connection").catch((e) => {
      throw tag("sign", e);
    });
    return connected(addr);
  };
  const cleanOAuthUrl = () => {
    try {
      const url = new URL(window.location.href);
      if (!OAUTH_PARAMS.some((p) => url.searchParams.has(p))) return;
      OAUTH_PARAMS.forEach((p) => url.searchParams.delete(p));
      window.history.replaceState(window.history.state, "", url);
    } catch (e) {
      /* cosmetic */
    }
  };
  let started = null;

  return {
    id: "privy",
    loginMethods: loginMethods.filter((m) => m !== "passkey"),
    /** Mounts the hidden React root; resolves when the SDK is ready (it then knows whether a session exists). */
    init() {
      if (started) return started;
      const host = document.createElement("div");
      host.id = "privy-root";
      document.body.appendChild(host);
      const config = {
        loginMethods,
        appearance: { theme: "dark", accentColor: "#FFEE50", walletChainType: "solana-only", showWalletLoginFirst: false },
        embeddedWallets: {
          ethereum: { createOnLogin: "off" },
          solana: { createOnLogin: "off" }, // whitelabel login: we create the wallet ourselves (ensureWallet)
          showWalletUIs: false, // our page shows the prompts; Privy signs without its confirmation modal
        },
        solana: {
          rpcs: {
            [chain.id]: { rpc: createSolanaRpc(chain.http), rpcSubscriptions: createSolanaRpcSubscriptions(chain.ws) },
          },
        },
      };
      const props = { appId: cfg.appId, config };
      if (cfg.clientId) props.clientId = cfg.clientId;
      createRoot(host).render(React.createElement(PrivyProvider, props, React.createElement(Bridge, { bridge })));
      started = waitFor((s) => s.ready, 45_000, "Privy SDK init").then(() => true);
      started.catch(() => {
        started = null;
      });
      return started;
    },
    /** The session Privy kept from an earlier visit, or null. */
    async restore() {
      const s = await waitFor((x) => x.ready, 45_000, "Privy SDK init");
      return sessionOf(s);
    },
    async sendCode(email) {
      // An earlier Privy session (another tab, the Portal, a passkey, another email) makes Privy LINK the new email to
      // that user instead of signing in ("cannot_link_more_of_type"). The user asked to sign in with THIS email, so the
      // stale session is closed first; signing in with the same email again lands on the same Privy user + wallet.
      if (bridge.state.authenticated) {
        await step("email", () => bridge.api.logout());
        await waitFor((x) => !x.authenticated, 15_000, "Privy logout");
      }
      await step("email", () => bridge.api.sendCode({ email }));
    },
    /** Checks the 6-digit code; resolves with the session (address is null until ensureWallet). */
    async verifyCode(code) {
      return step("code", async () => {
        if (bridge.state.authenticated) {
          // a session came back between "send code" and "sign in" (another tab): close it, the code is still valid
          await bridge.api.logout();
          await waitFor((x) => !x.authenticated, 15_000, "Privy logout");
        }
        await bridge.api.loginWithCode({ code });
        const s = await waitFor((x) => x.authenticated && !!x.user, 45_000, "Privy login");
        return sessionOf(s);
      });
    },
    /** OAuth (only when the site enables it): redirects to the provider; the page is left, nothing resolves after. */
    async loginWithOAuth(provider) {
      if (!methods.includes(provider) || provider === "email") throw tag("oauth", Error(`Login method ${provider} is not enabled`));
      await step("oauth", () => bridge.api.initOAuth({ provider }));
      return null;
    },
    /** True when this page load is the return from an OAuth provider. */
    oauthPending() {
      try {
        const q = new URLSearchParams(window.location.search);
        return OAUTH_PARAMS.every((p) => q.has(p));
      } catch (e) {
        return false;
      }
    },
    /** The return from an OAuth provider: Privy's hook finishes the login on its own; wait for it. */
    async completeOAuth() {
      return step("oauth", async () => {
        try {
          const s = await waitFor(
            (x) => x.authenticated && !!x.user,
            60_000,
            "Privy OAuth login",
            (x) => (x.oauthState?.status === "error" ? x.oauthState.error || Error("OAuth login failed") : null),
          );
          return sessionOf(s);
        } finally {
          cleanOAuthUrl();
        }
      });
    },
    /** OPTIONAL: adds a passkey (Face ID) to the signed-in user. WebAuthn create(): call it straight from a click. */
    async savePasskey() {
      return step("passkey", async () => {
        const before = passkeys(bridge.state.user).length;
        await bridge.api.linkWithPasskey();
        await waitFor((s) => passkeys(s.user).length > before, 30_000, "Privy passkey link");
        return sessionOf(bridge.state);
      });
    },
    /** WebAuthn get() with a discoverable credential: call it straight from a click. */
    async signInWithPasskey() {
      return step("signin", async () => {
        await bridge.api.loginWithPasskey();
        const s = await waitFor((x) => x.authenticated && !!x.user, 45_000, "Privy passkey login");
        return sessionOf(s);
      });
    },
    /** The user's embedded Solana wallet, created on first use. Returns its address. */
    async ensureWallet() {
      return step("wallet", async () => {
        let addr = embeddedSolana(bridge.state.user)?.address;
        if (!addr) {
          try {
            const out = await bridge.api.createWallet();
            addr = out?.wallet?.address || null;
          } catch (e) {
            // created a moment ago (another tab, a retry): fine, the linked account shows up below
            if (!/already has/i.test(String(e?.message))) throw e;
          }
          const s = await waitFor((x) => !!embeddedSolana(x.user), 60_000, "Privy Solana wallet");
          addr = embeddedSolana(s.user).address;
        }
        // signing needs the wallet connection: usually there at once; signTransaction / signMessage wait for it too
        if (!connected(addr)) {
          await waitFor(() => !!connected(addr), 15_000, "Privy wallet connection").catch((e) => console.warn("[privy] wallet connection still pending", e.message));
        }
        return addr;
      });
    },
    session: () => sessionOf(bridge.state),
    /** Signs a serialized transaction (Uint8Array) and returns the signed wire bytes. Nothing is sent. */
    async signTransaction(wire) {
      const wallet = await signer();
      const out = await step("sign", () => bridge.api.signTransaction({ transaction: wire, wallet, chain: chain.id, options: { uiOptions: { showWalletUIs: false } } }));
      if (out.signedTransaction.length === 64) throw tag("sign", Error("provider returned a bare signature instead of a signed transaction"));
      return out.signedTransaction;
    },
    /** Signs a message (Uint8Array) with the embedded Solana wallet; returns the 64-byte ed25519 signature. Sends nothing. */
    async signMessage(message) {
      const wallet = await signer();
      const out = await step("sign", () => bridge.api.signMessage({ message, wallet, options: { uiOptions: { showWalletUIs: false } } }));
      return out.signature;
    },
    /** Privy's own export screen (the key is shown by Privy, never to this page). Resolves when it is closed. */
    async exportKey() {
      const addr = embeddedSolana(bridge.state.user)?.address;
      await step("export", () => bridge.api.exportWallet(addr ? { address: addr } : undefined));
      return { opened: true };
    },
    /** Privy's funding screen (card / Apple Pay / exchange transfer): mainnet only, funding methods set in the dashboard. */
    async fundWallet({ address, amount }) {
      await step("fund", () => bridge.api.fundWallet({ address, options: { chain: chain.id, amount: String(amount) } }));
      return { opened: true };
    },
    async logout() {
      await bridge.api.logout();
    },
    debug: () => summary(bridge.state),
  };
}
