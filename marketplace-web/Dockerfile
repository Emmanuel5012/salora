# Container image for staging/production hosts such as Azure App Service (build context: this folder).
# Next.js standalone server on port 8080 (set WEBSITES_PORT=8080 on Azure). No secrets are baked in: API_BASE_URL and the
# other settings are environment variables set on the host.
FROM node:22-alpine AS build
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
RUN npm run build

FROM node:22-alpine
ENV NODE_ENV=production HOSTNAME=0.0.0.0 PORT=8080 NEXT_TELEMETRY_DISABLED=1
WORKDIR /app
COPY --from=build /app/.next/standalone ./
COPY --from=build /app/.next/static ./.next/static
COPY --from=build /app/public ./public
USER node
EXPOSE 8080
CMD ["node", "server.js"]
