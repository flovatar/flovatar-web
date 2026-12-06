// The Portal: Privy embedded Solana wallet ("your Solana account with Face ID"), docs/PORTAL.md.
//
// Privy's headless (whitelabel) hooks run inside a hidden React root and are exposed to the Alpine page through a small
// bridge object, exactly as in the wallet lab that passed on real devices (flovatar-solana/wallet-lab/web/src/providers/
// privy.jsx): email -> sendCode -> loginWithCode -> linkWithPasskey (Face ID) -> createWallet (Solana). Returning
// users: loginWithPasskey. The email code is typed in OUR page; nothing opens in a popup.
//
// The portal only ever asks this wallet to SIGN one thing: the SOL deposit of a crossing (signTransaction). The FUB
// pages on the same host (docs/SOLANA-FUB.md) also use signMessage (wallet sign-in) and signTransaction (commit,
// publish, mint). The page never sees a key. Only the public App ID reaches the browser.
import React, { useEffect, useRef } from "react";
import { createRoot } from "react-dom/client";
import { PrivyProvider, usePrivy, useLoginWithEmail, useLoginWithPasskey, useLinkWithPasskey, useLogout } from "@privy-io/react-auth";
import { useWallets, useCreateWallet, useSignTransaction, useSignMessage, useExportWallet, useFundWallet } from "@privy-io/react-auth/solana";
import { createSolanaRpc, createSolanaRpcSubscriptions } from "@solana/kit";

const CHAINS = {
  devnet: { id: "solana:devnet", http: "https://api.devnet.solana.com", ws: "wss://api.devnet.solana.com" },
  testnet: { id: "solana:testnet", http: "https://api.testnet.solana.com", ws: "wss://api.testnet.solana.com" },
  "mainnet-beta": { id: "solana:mainnet", http: "https://api.mainnet-beta.solana.com", ws: "wss://api.mainnet-beta.solana.com" },
};

function Bridge({ bridge }) {
  const privy = usePrivy();
  const email = useLoginWithEmail();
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
    passkeyLoginState: passkeyLogin.state,
    passkeyLinkState: passkeyLink.state,
  };
  ref.current.api = {
    sendCode: email.sendCode,
    loginWithCode: email.loginWithCode,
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

/**
 * @param cfg.appId     Privy App ID (public)
 * @param cfg.clientId  optional Privy app client id (public)
 * @param cfg.cluster   devnet | testnet | mainnet-beta (the cluster of the portal service)
 */
export function createPrivyProvider(cfg) {
  const chain = CHAINS[cfg.cluster] || CHAINS.devnet;
  const bridge = {
    state: {},
    api: {},
    listeners: new Set(),
    emit() {
      for (const f of [...this.listeners]) f(this.state);
    },
  };
  // wait until predicate(state) is true (state updates arrive through React renders)
  const waitFor = (pred, ms = 20_000, what = "Privy") =>
    new Promise((resolve, reject) => {
      if (pred(bridge.state)) return resolve(bridge.state);
      const t = setTimeout(() => {
        bridge.listeners.delete(f);
        reject(Error(`${what}: timed out`));
      }, ms);
      const f = (s) => {
        if (pred(s)) {
          clearTimeout(t);
          bridge.listeners.delete(f);
          resolve(s);
        }
      };
      bridge.listeners.add(f);
    });

  const embeddedSolana = (user) =>
    (user?.linkedAccounts ?? []).find((a) => a.type === "wallet" && a.chainType === "solana" && (a.walletClientType === "privy" || a.connectorType === "embedded"));
  const passkeys = (user) => (user?.linkedAccounts ?? []).filter((a) => a.type === "passkey");
  const sessionOf = (s) => {
    if (!s.authenticated) return null;
    const w = embeddedSolana(s.user);
    const em = (s.user?.linkedAccounts ?? []).find((a) => a.type === "email");
    return { userId: s.user?.id, email: em?.address ?? s.user?.email?.address ?? "", address: w?.address ?? null, passkeys: passkeys(s.user).length };
  };
  let started = null;

  return {
    id: "privy",
    /** Mounts the hidden React root; resolves when the SDK is ready (it then knows whether a session exists). */
    init() {
      if (started) return started;
      const host = document.createElement("div");
      host.id = "privy-root";
      document.body.appendChild(host);
      const config = {
        loginMethods: ["email", "passkey"],
        appearance: { theme: "dark", accentColor: "#FFEE50", walletChainType: "solana-only", showWalletLoginFirst: false },
        embeddedWallets: {
          ethereum: { createOnLogin: "off" },
          solana: { createOnLogin: "off" }, // whitelabel login: we create the wallet ourselves (Privy docs)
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
      started = waitFor((s) => s.ready, 30_000, "Privy SDK init").then(() => true);
      started.catch(() => { started = null; });
      return started;
    },
    /** The session Privy kept from an earlier visit, or null. */
    async restore() {
      const s = await waitFor((x) => x.ready);
      return sessionOf(s);
    },
    async sendCode(email) {
      await bridge.api.sendCode({ email });
    },
    async verifyCode(code) {
      await bridge.api.loginWithCode({ code });
      const s = await waitFor((x) => x.authenticated, 20_000, "Privy login");
      return { hasPasskey: passkeys(s.user).length > 0, address: embeddedSolana(s.user)?.address ?? null };
    },
    /** WebAuthn create(): call it straight from a click. */
    async savePasskey() {
      const before = passkeys(bridge.state.user).length;
      await bridge.api.linkWithPasskey();
      await waitFor((s) => passkeys(s.user).length > before, 20_000, "Privy passkey link");
    },
    /** WebAuthn get() with a discoverable credential: call it straight from a click. */
    async signInWithPasskey() {
      await bridge.api.loginWithPasskey();
      const s = await waitFor((x) => x.authenticated, 30_000, "Privy passkey login");
      return sessionOf(s);
    },
    /** The user's embedded Solana wallet, created on first use. Returns its address once the wallet can sign. */
    async ensureWallet() {
      let s = bridge.state;
      if (!embeddedSolana(s.user)) await bridge.api.createWallet();
      s = await waitFor((x) => !!embeddedSolana(x.user), 30_000, "Privy Solana wallet");
      const addr = embeddedSolana(s.user).address;
      await waitFor((x) => x.wallets?.some((w) => w.address === addr), 30_000, "Privy wallet connection");
      return addr;
    },
    session: () => sessionOf(bridge.state),
    /** Signs a serialized transaction (Uint8Array) and returns the signed wire bytes. Nothing is sent. */
    async signTransaction(wire) {
      const addr = embeddedSolana(bridge.state.user)?.address;
      const wallet = bridge.state.wallets?.find((w) => w.address === addr);
      if (!wallet) throw Error("Privy Solana wallet not connected yet");
      const out = await bridge.api.signTransaction({ transaction: wire, wallet, chain: chain.id, options: { uiOptions: { showWalletUIs: false } } });
      if (out.signedTransaction.length === 64) throw Error("provider returned a bare signature instead of a signed transaction");
      return out.signedTransaction;
    },
    /** Signs a message (Uint8Array) with the embedded Solana wallet; returns the 64-byte ed25519 signature. Sends nothing. */
    async signMessage(message) {
      const addr = embeddedSolana(bridge.state.user)?.address;
      const wallet = bridge.state.wallets?.find((w) => w.address === addr);
      if (!wallet) throw Error("Privy Solana wallet not connected yet");
      const out = await bridge.api.signMessage({ message, wallet, options: { uiOptions: { showWalletUIs: false } } });
      return out.signature;
    },
    /** Privy's own export screen (the key is shown by Privy, never to this page). Resolves when it is closed. */
    async exportKey() {
      const addr = embeddedSolana(bridge.state.user)?.address;
      await bridge.api.exportWallet(addr ? { address: addr } : undefined);
      return { opened: true };
    },
    /** Privy's funding screen (card / Apple Pay / exchange transfer): mainnet only, funding methods set in the dashboard. */
    async fundWallet({ address, amount }) {
      await bridge.api.fundWallet({ address, options: { chain: chain.id, amount: String(amount) } });
      return { opened: true };
    },
    async logout() {
      await bridge.api.logout();
    },
    debug: () => ({
      ready: bridge.state.ready,
      authenticated: bridge.state.authenticated,
      passkeys: passkeys(bridge.state.user).length,
      linked: (bridge.state.user?.linkedAccounts ?? []).map((a) => a.type + (a.chainType ? `:${a.chainType}` : "")),
      emailState: bridge.state.emailState?.status,
      passkeyState: bridge.state.passkeyLoginState?.status,
    }),
  };
}
