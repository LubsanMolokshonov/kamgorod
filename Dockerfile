FROM php:8.2-apache

# Install system dependencies
RUN apt-get update && apt-get install -y \
    git \
    curl \
    libpng-dev \
    libonig-dev \
    libxml2-dev \
    libzip-dev \
    zip \
    unzip \
    libfreetype6-dev \
    libjpeg62-turbo-dev \
    libwebp-dev \
    librsvg2-bin \
    cron \
    antiword \
    poppler-utils \
    wv \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) gd

# Install PHP extensions
RUN docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath zip

# Enable Apache modules (rewrite + proxy для /ai-chat)
RUN a2enmod rewrite proxy proxy_http headers

# Install Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Set working directory
WORKDIR /var/www/html

# Copy application files
COPY . /var/www/html

# Install PHP dependencies
RUN composer install --no-dev --optimize-autoloader

# Set permissions
RUN chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html

# Configure Apache DocumentRoot
RUN sed -i 's!/var/www/html!/var/www/html!g' /etc/apache2/sites-available/000-default.conf \
    && sed -i 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf

# Setup cron jobs for email automation
RUN echo "*/5 * * * * www-data php /var/www/html/cron/process-email-journey.php >> /var/log/cron-email.log 2>&1" > /etc/cron.d/email-automation \
    && echo "*/5 * * * * www-data php /var/www/html/cron/process-webinar-emails.php >> /var/log/cron-webinar.log 2>&1" >> /etc/cron.d/email-automation \
    && echo "*/5 * * * * www-data php /var/www/html/cron/process-autowebinar-emails.php >> /var/log/cron-autowebinar.log 2>&1" >> /etc/cron.d/email-automation \
    && echo "*/5 * * * * www-data php /var/www/html/cron/process-inbound-emails.php >> /var/log/cron-inbound.log 2>&1" >> /etc/cron.d/email-automation \
    && echo "*/5 * * * * www-data /usr/local/bin/php /var/www/html/cron/process-material-emails.php --send >> /var/log/cron-material.log 2>&1" >> /etc/cron.d/email-automation \
    && echo "7,22,37,52 * * * * www-data /usr/local/bin/php /var/www/html/scripts/email-growth-h05.php --send >> /var/log/cron-growth-h05.log 2>&1" >> /etc/cron.d/email-automation \
    && echo "*/5 * * * * www-data php /var/www/html/cron/process-publication-formatting.php >> /var/log/cron-pub-format.log 2>&1" >> /etc/cron.d/email-automation \
    && echo "*/5 * * * * www-data php /var/www/html/cron/process-publication-images.php >> /var/log/cron-pub-images.log 2>&1" >> /etc/cron.d/email-automation \
    && echo "*/5 * * * * www-data php /var/www/html/cron/process-course-emails.php >> /var/log/cron-course.log 2>&1" >> /etc/cron.d/email-automation \
    && echo "*/15 * * * * www-data php /var/www/html/cron/payment-recovery.php >> /var/log/cron-payment-recovery.log 2>&1" >> /etc/cron.d/email-automation \
    && echo "*/10 * * * * www-data php /var/www/html/cron/process-max-course-recommendations.php --send >> /var/log/cron-max-course-recommendations.log 2>&1" >> /etc/cron.d/email-automation \
    && echo "* * * * * www-data /usr/local/bin/php /var/www/html/cron/process-material-generations.php >> /var/log/cron-material-gen.log 2>&1" >> /etc/cron.d/email-automation \
    && echo "0 * * * * www-data php /var/www/html/cron/subscription-reminders.php >> /var/log/cron-subscription.log 2>&1" >> /etc/cron.d/email-automation \
    && chmod 0644 /etc/cron.d/email-automation \
    && for log in cron-max-course-recommendations cron-material cron-material-gen cron-growth-h05; do \
        install -m 0640 -o www-data -g www-data /dev/null "/var/log/$log.log" || exit 1; \
    done

# Expose port 80
EXPOSE 80

# Start cron and Apache
CMD service cron start && apache2-foreground
