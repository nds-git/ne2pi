FROM nginx:1.23-alpine

# Удаляем стандартный файл конфигурации
RUN rm /etc/nginx/conf.d/default.conf

# Копируем ваш конфигурационный файл Nginx
COPY default.conf /etc/nginx/conf.d/

# Открываем порт 80
EXPOSE 80

# Запускаем Nginx
CMD ["nginx", "-g", "daemon off;"]