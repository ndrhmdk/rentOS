import type { NextConfig } from "next";
import path from "node:path";

type RemotePatternEntry = Exclude<
  NonNullable<NonNullable<NextConfig["images"]>["remotePatterns"]>[number],
  URL
>;

function storagePatternsFromOrigin(origin: string): RemotePatternEntry[] {
  try {
    const url = new URL(origin);
    if (url.protocol !== "http:" && url.protocol !== "https:") return [];
    const protocol: "http" | "https" =
      url.protocol === "http:" ? "http" : "https";
    const base = {
      protocol,
      hostname: url.hostname,
      ...(url.port ? { port: url.port } : {}),
    };
    return [
      { ...base, pathname: "/storage/v1/object/public/**" },
      { ...base, pathname: "/storage/v1/object/sign/**" },
    ];
  } catch {
    return [];
  }
}

const configuredSupabaseOrigins = [
  "http://127.0.0.1:54321",
  "http://localhost:54321",
  "https://rnzjpgntyfwsrsvdrqfy.supabase.co",
  process.env.NEXT_PUBLIC_SUPABASE_URL,
  process.env.SUPABASE_STORAGE_ORIGIN,
].filter((value): value is string => Boolean(value && value.trim() !== ""));

const uniqueOrigins = Array.from(new Set(configuredSupabaseOrigins));

const nextConfig: NextConfig = {
  images: {
    // AVIF when the browser accepts it, WebP otherwise. 60 is for photos
    // under the homepage; 75 stays for screens that already request it.
    formats: ["image/avif", "image/webp"],
    qualities: [60, 75],
    // Local Supabase Storage is on loopback. Only allow that in non-production builds.
    dangerouslyAllowLocalIP: process.env.NODE_ENV !== "production",
    remotePatterns: uniqueOrigins.flatMap(storagePatternsFromOrigin),
  },
  cacheComponents: true,
  partialPrefetching: true,
  turbopack: {
    // Tokens are inlined in src/app/globals.css so the app stays self-contained.
    root: path.resolve(__dirname),
    rules: {
      "*.css": {
        loaders: ["@tailwindcss/turbopack"],
        as: "*.css",
      },
    },
  },
};

export default nextConfig;
