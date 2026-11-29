FROM node:22-alpine AS build

WORKDIR /app

COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --legacy-peer-deps

COPY frontend/ ./

ARG VITE_API_BASE_URL=/api
ARG VITE_APP_SURFACE=public
ARG VITE_REVERB_APP_KEY=smart-drink-key
ARG VITE_PUBLIC_APP_URL=https://drinks.hmmh.click
ENV VITE_API_BASE_URL=${VITE_API_BASE_URL}
ENV VITE_APP_SURFACE=${VITE_APP_SURFACE}
ENV VITE_REVERB_APP_KEY=${VITE_REVERB_APP_KEY}
ENV VITE_PUBLIC_APP_URL=${VITE_PUBLIC_APP_URL}

RUN npm run lint && npm run test && npm run build

FROM nginx:1.27-alpine

ARG VITE_APP_SURFACE=public
COPY docker/frontend/default.${VITE_APP_SURFACE}.conf /etc/nginx/conf.d/default.conf
COPY --from=build /app/dist /usr/share/nginx/html

EXPOSE 80
