import type { NextConfig } from "next";

const nextConfig: NextConfig = {
  // Self-contained server for the production image (docker/node/Dockerfile)
  output: "standalone",
  // Tenants are served from subdomains, also in development (demo.localhost:3000)
  allowedDevOrigins: ["*.localhost"],
  poweredByHeader: false,
};

export default nextConfig;
