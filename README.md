# Bitrix24.CopyTimeline

## История взаимодействий при переходе между воронками

При создании сделки обработчик связывает с ней активности исходной сделки, её компании и контакта. Для получения связей используются прямые SQL-запросы к таблицам активностей Битрикс24. Сценарий подходит для передачи сделки в другую воронку с сохранением контекста работы с клиентом.

<strong>Общий алгоритм</strong>
<BR>
<div>В систему добавляется событие на добавление сделки</div>
<BR>
<img width="1151" height="619" alt="изображение" src="https://github.com/user-attachments/assets/4baac2d4-e8f3-47ce-ad00-b4d927a46f98" />
<BR>
<BR>
<div>Отрабатывает функция addBindings(&$arFields)</div>
<BR>
<img width="1644" height="778" alt="изображение" src="https://github.com/user-attachments/assets/e1f6b0b7-a275-441c-a473-d8b17150a71a" />
<BR>
<BR>
<div>В функции addBindings(&$arFields) вызываются методы для проброса таймлайна различных подсущностей сделки</div>
<BR>
<ul>
  <li>\SB\Deals::copyDealTimeline - проброс таймлайна самой сделки</li>
  <li>\SB\Deals::copyDealCompanyTimeline - проброс таймлайна компании сделки</li>
  <li>\SB\Deals::copyDealCotactTimeline - проброс таймлайна контакта сделки</li>
</ul>

 Методы используют прямые запросы к таблицам <strong style="color:navy;">b_crm_act_bind</strong> и <strong style="color:navy;">b_crm_act</strong> БД для ускорения получения даннях с помощью <strong style="color:navy;">LEFT JOIN</strong>
