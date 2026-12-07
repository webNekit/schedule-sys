#!/bin/bash

# Скрипт для добавления ссылок на WindowCloser и VersionCompare в меню

FILE="resources/views/components/layouts/app.blade.php"

echo "Добавление ссылок в меню..."

# Добавляем после строки с "Поиск замен"
sed -i '' "/\['label' => 'Поиск замен'/a\\
                ['label' => 'Закрытие окон', 'href' => route('schedule.window-closer'), 'active' => request()->routeIs('schedule.window-closer')],\\
                ['label' => 'Сравнение версий', 'href' => route('schedule.compare'), 'active' => request()->routeIs('schedule.compare')]," "$FILE"

if [ $? -eq 0 ]; then
    echo "✅ Ссылки успешно добавлены в меню!"
    echo ""
    echo "Теперь доступны страницы:"
    echo "  - /schedule/window-closer  (Закрытие окон)"
    echo "  - /schedule/compare        (Сравнение версий)"
else
    echo "❌ Ошибка при редактировании файла"
    echo "Попробуйте вручную добавить в resources/views/components/layouts/app.blade.php"
    echo ""
    echo "После строки 39 добавьте:"
    echo "                ['label' => 'Закрытие окон', 'href' => route('schedule.window-closer'), 'active' => request()->routeIs('schedule.window-closer')],"
    echo "                ['label' => 'Сравнение версий', 'href' => route('schedule.compare'), 'active' => request()->routeIs('schedule.compare')],"
fi
