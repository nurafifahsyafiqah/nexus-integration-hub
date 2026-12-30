FROM php:8.3-cli
WORKDIR /app
COPY bin ./bin
COPY database ./database
COPY public ./public
COPY simulator ./simulator
COPY src ./src
RUN mkdir storage && chown www-data storage
ENV NEXUS_HOST=0.0.0.0
USER www-data
EXPOSE 8080
CMD ["php", "bin/start.php"]
