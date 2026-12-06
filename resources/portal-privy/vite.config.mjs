// The Portal's Privy chunk (docs/PORTAL.md): ONE ES module (`index.js`, exports createPrivyProvider) plus the lazy chunks
// Privy splits off by itself, written to public/js/portal-privy/. Same Privy version, React version and polyfills as the
// wallet lab that was tested on real devices. The portal page imports index.js only when the Face ID account is used.
import { defineConfig } from "vite";
import react from "@vitejs/plugin-react";
import { nodePolyfills } from "vite-plugin-node-polyfills";

export default defineConfig({
  root: import.meta.dirname,
  // chunks import each other with relative paths, wherever the page puts the folder
  base: "./",
  plugins: [react(), nodePolyfills({ include: ["buffer", "crypto", "stream", "util", "process", "events"], globals: { Buffer: true, process: true, global: true } })],
  define: { "process.env.NODE_ENV": JSON.stringify("production") },
  build: {
    outDir: process.env.PORTAL_PRIVY_OUT || "../../public/js/portal-privy",
    emptyOutDir: true,
    target: "es2022",
    sourcemap: false,
    chunkSizeWarningLimit: 6000,
    lib: { entry: "src/index.jsx", formats: ["es"], fileName: () => "index.js" },
    rollupOptions: { output: { chunkFileNames: "c/[name]-[hash].js", assetFileNames: "c/[name]-[hash][extname]" } },
  },
});
