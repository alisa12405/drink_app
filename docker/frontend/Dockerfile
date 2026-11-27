FROM node:22-alpine AS build

WORKDIR /app

COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --legacy-peer-deps

COPY frontend/ ./

ARG VITE_API_BASE_URL=/api
ARG VITE_APP_SURFACE=public
ENV VITE_API_BASE_URL=${VITE_API_BASE_URL}
ENV VITE_APP_SURFACE=${VITE_APP_SURFACE}

RUN npm run lint && npm run build

FROM nginx:1.27-alpine

ARG VITE_APP_SURFACE=public
COPY docker/frontend/default.${VITE_APP_SURFACE}.conf /etc/nginx/conf.d/default.conf
COPY --from=build /app/dist /usr/share/nginx/html

EXPOSE 80
