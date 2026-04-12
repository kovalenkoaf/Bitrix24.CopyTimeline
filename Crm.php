<?php


namespace SB\Handler;

use SB\Company;
use SB\Contacts;
use SB\Deals;
use SB\Tasks;
use SB\Defines;
use SB\Handler;
use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;
use SB\Leads;
use SB\Users;
use SB\Traits\CheckFields;
use SB\Traits\Singleton;

use Bitrix\Crm\Service;
use Bitrix\Crm\Item;

class Crm
{
    use Singleton, CheckFields;

    protected static $PreviousSmartStage = null;
    protected static $dealBeforeUpdate = [];
    protected static $dealBeforeUpdateContactsIds = [];

    protected static $beforeUpdateCompanyData = [];
    protected static $beforeUpdateContactCompany = false;
    protected static $beforeUpdateCompanyContacts = [];
    public static $companyUpdate = true;
    public static $updateFromCode = false;
    public static $cronSearchDuplicates = false;

    public static array $dealError = [];

    public static $prevCompanyData = [];

    protected static $disabledToUpdateRevenueCompanyIds = [];

    public function __construct()
    {
        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnBeforeCrmContactAdd",
            array($this, 'OnContact_checkDuplicates')
        );
        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnBeforeCrmContactAdd",
            array($this, 'fillTags')
        );
        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnBeforeCrmContactUpdate",
            array($this, 'OnContact_checkDuplicates')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnBeforeCrmCompanyAdd",
            array($this, 'OnCompanyUpdate')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnBeforeCrmCompanyUpdate",
            array($this, 'OnBeforeCrmCompanyUpdate_checkResponsible')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnBeforeCrmCompanyUpdate",
            array($this, 'OnCompanyUpdate')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnBeforeCrmDealUpdate",
            array($this, 'OnBeforeCrmDealUpdate')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnBeforeCrmDealAdd",
            array($this, 'onBeforeCrmDealAdd')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnBeforeCrmDealAdd",
            array($this, 'autoDistributionDeal')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnAfterCrmDealAdd",
            array($this, 'addBindings')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnAfterCrmDealAdd",
            array($this, 'getResponsibleManagerId')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnAfterCrmDealUpdate",
            array($this, 'checkContactType')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnAfterCrmDealUpdate",
            array($this, 'addReturnClientTask')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnAfterCrmDealAdd",
            array($this, 'checkContactType')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnAfterCrmDealAdd",
            array($this, 'addObserver')
        );


        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnAfterCrmCompanyUpdate",
            array($this, 'OnAfterCrmCompanyUpdate')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnBeforeCrmContactUpdate",
            array($this, 'OnBeforeCrmContactUpdate_checkResponsible')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnAfterCrmContactUpdate",
            array($this, 'OnAfterCrmContactUpdate_checkResponsible')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnAfterCrmCompanyAdd",
            array($this, 'OnCompany_checkNameDuplicates')
        );
        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnAfterCrmCompanyUpdate",
            array($this, 'OnCompany_checkNameDuplicates')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnBeforeCrmLeadAdd",
            array($this, 'onBeforeCrmLeadAdd')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnAfterCrmLeadAdd",
            array($this, 'OnAfterCrmLeadAdd')
        );

        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnAfterCrmLeadUpdate",
            array($this, 'OnAfterCrmLeadUpdate')
        );

        EventManager::getInstance()->addEventHandler(
            'crm', 'OnAfterCrmAddEvent',
            [$this, 'OnAfterCrmAddEvent']
        );

        EventManager::getInstance()->addEventHandler(
            'crm', 'OnActivityAdd',
            array($this, 'OnActivityAdd')
        );

        EventManager::getInstance()->addEventHandler(
            'crm', 'OnBeforeDealMoveToCategory',
            array($this, 'OnBeforeDealMoveToCategory')
        );

        EventManager::getInstance()->addEventHandler(
            'crm', 'OnAfterEntityMerge',
            array($this, 'OnAfterEntityMerge')
        );

        EventManager::getInstance()->addEventHandler(
            'crm', 'onCrmDynamicItemUpdate',
            array($this, 'SmartTasksClose')
        );

        //region Расширить поля для быстрого создания контакта (https://thefirstbit.ru/company/personal/user/768/tasks/task/view/16439/?login=yes)
        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnBeforeCrmContactAdd",
            array($this, 'fillContactCustomFields'),
            1
        );
        //endregion
        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnAfterCrmDealUpdate",
            array($this, 'addContactBindings')
        );
        //формируем поле сделки "первая или повторная продажа" при закрытии сделки
        EventManager::getInstance()->addEventHandler(
            "crm",
            "OnBeforeCrmDealUpdate",
            array($this, 'setSaleType')
        );
    }

    public function SmartTasksClose($data)
    {

        \CModule::IncludeModule('crm');
        Loader::includeModule('tasks');

        //Получаем поля Смарт-процесса
        $id = $data->getParameters()["id"];
        $entity_id = $data->getParameters()["item"]->getEntityTypeId();
        $TaskPrefix = [\SB\Defines::CRM_CHINA_HR_ID => "T8a", \SB\Defines::CRM_CLIENT_CONFIRMATION_ID => "Ta3"];
        $StagePrefix = [\SB\Defines::CRM_CHINA_HR_ID => "DT138_9", \SB\Defines::CRM_CLIENT_CONFIRMATION_ID => "DT163_13"];

        //Проверяем принадлежность элемента к нужному процессу
        if ($entity_id == \SB\Defines::CRM_CHINA_HR_ID || $entity_id == \SB\Defines::CRM_CLIENT_CONFIRMATION_ID) {
            $factory = Service\Container::getInstance()->getFactory($entity_id);
            $smartFields = null;
            $smartItem = $factory->getItem($id);
            if ($smartItem) {
                $smartFields = $smartItem->getData();
            }

            //Проверяем текущую стадию процесса и было ли изменение
            if ($smartFields["STAGE_ID"] == $StagePrefix[$entity_id] . ":FAIL" || ($smartFields["STAGE_ID"] == $StagePrefix[$entity_id] . ":SUCCESS") && static::$PreviousSmartStage != $smartFields["STAGE_ID"]) {

                //Получаем все задачи привязанные к процессу
                $rsTasks = \CTasks::GetList(
                    ['ID' => 'ASC'],
                    [
                        "UF_CRM_TASK" => $TaskPrefix[$entity_id] . '_' . $id,
                        "CHECK_PERMISSIONS" => 'N',
                        "!REAL_STATUS" => 5,
                    ],
                    ['ID', 'UF_CRM_TASK', 'TITLE']
                );
                //Перебираем и закрываем задачи процесса
                while ($arTask = $rsTasks->fetch()) {
                    $oTask = \CTaskItem::getInstance($arTask['ID'], 1);
                    try {
                        \SB\Handler\Tasks::$autoClose = true;
                        $oTask->complete();

                        $arFields = ['STATUS' => \CTasks::STATE_COMPLETED, 'UPDATE_FROM_WORKFLOW' => 'Y'];
                        $oTask->Update($arFields);
                    } catch (TasksException $e) {
                    }
                    \SB\Handler\Tasks::$autoClose = false;
                }
            }
            static::$PreviousSmartStage = $smartFields["STAGE_ID"];
        }
    }

    function OnAfterEntityMerge(\Bitrix\Main\Event $event)
    {
        global $DB, $USER;
        $entityTypeId = $event->getParameter('entityTypeID');
        if ($entityTypeId == \CCrmOwnerType::Company) {
            $targetCompanyId = $event->getParameter('targetEntityID');
            file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/upload/cont-marge.txt', $targetCompanyId . PHP_EOL, FILE_APPEND);
            $arCompany = \CCrmCompany::GetById($targetCompanyId, false);
            $rsComIds = $DB->Query('SELECT * FROM b_crm_contact_company WHERE COMPANY_ID=' . intval($arCompany['ID']));
            while ($arComId = $rsComIds->fetch()) {
                $contactId = intval($arComId['CONTACT_ID']);
                $arContact = \CCrmContact::GetById($contactId, false);
                file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/upload/cont-marge.txt', $contactId . PHP_EOL, FILE_APPEND);
                if ($arCompany['ASSIGNED_BY_ID'] != $arContact['ASSIGNED_BY_ID']) {
                    \SB\Contacts::delegate($arContact['ID'], $arCompany['ASSIGNED_BY_ID'], $arContact['ASSIGNED_BY_ID']);
                    if (\CModule::IncludeModule('im')) {
                        $arMessageFields = array(
                            "TO_USER_ID" => $USER->GetID(),
                            "FROM_USER_ID" => 0,
                            "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                            "NOTIFY_MODULE" => "im",
                            "NOTIFY_TAG" => "",
                            "NOTIFY_EVENT" => "default",
                            "NOTIFY_MESSAGE" => 'Ответсвенным за контакт установлен сотрудник, ответственный за компанию "' . $arCompany['TITLE'] . '".',
                        );
                        \CIMNotify::Add($arMessageFields);
                    }
                }
            }
        }
    }

    //Хендлер для события OnAfterCrmDealAdd
    //дбавляем наблюдателем руководителя, который создал запрос на вакансию.
    public static function addObserver($arFields)
    {
        $arDeal = \SB\Deals::getDealData($arFields['ID']);

        if ($arDeal['CATEGORY_ID'] == \SB\Defines::DEAL_HR_CATEGORY_ID && $arDeal["PARENT_ID_178"]) {

            \CModule::IncludeModule('crm');

            // получение фабрики типа смарт-процесса
            $type_id = \SB\Defines::CRM_SMART_HR_ID;
            $factory = Service\Container::getInstance()->getFactory($type_id);

            // получение элемента
            $item_id = $arDeal["PARENT_ID_178"];
            $smartItem = $factory->getItem($item_id);
            if ($smartItem) {
                $smartFields = $smartItem->getData();

                //добавление наблюдателя
                $observersIds = \Bitrix\Crm\Observer\ObserverManager::getEntityObserverIDs(\CCrmOwnerType::Deal, intval($arDeal["ID"]));
                $observersIds[] = $smartFields['CREATED_BY'];
                $observersIds = array_unique($observersIds);
                \Bitrix\Crm\Observer\ObserverManager::registerBulk($observersIds, \CCrmOwnerType::Deal, intval($arDeal["ID"]));
            }
        }
    }

    public static function checkContactType($arFields)
    {
        $arDeal = \SB\Deals::getDealData($arFields['ID']);

        if ($arDeal['CATEGORY_ID'] == \SB\Defines::DEAL_HR_CATEGORY_ID && $arDeal['CONTACT_ID']) {
            $arContact = \SB\Contacts::getContactData($arDeal['CONTACT_ID']);
            if ($arContact['TYPE_ID'] != 'UC_G2SGDH') {
                $contact = new \CCrmContact(false);
                $fields = ['TYPE_ID' => 'UC_G2SGDH'];
                $contact->Update($arContact['ID'], $fields);
            }
        }
    }

    public static function addContactBindings($arFields)
    {
        global $DB;
        $arDeal = \SB\Deals::getDealData($arFields['ID']);
        \SB\Deals::$dealComentTexts = \SB\Deals::getDealCommentTexts($arFields['ID']);
        if ($arDeal['CATEGORY_ID'] == \SB\Defines::DEAL_TELEMARKETING_CATEGORY_ID) {
            if ($arDeal["COMPANY_ID"] && $arDeal["COMPANY_ID"] != self::$dealBeforeUpdate['COMPANY_ID']) {
                \SB\Deals::copyDealCompanyTimeline($arDeal["COMPANY_ID"], $arFields['ID']);
            }

            $rsComIds = $DB->Query('SELECT * FROM b_crm_deal_contact  WHERE DEAL_ID=' . intval($arFields['ID']));
            while ($arComId = $rsComIds->fetch()) {
                if (!self::$dealBeforeUpdateContactsIds[intval($arComId['CONTACT_ID'])]) {
                    \SB\Deals::copyDealCotactTimeline(intval($arComId['CONTACT_ID']), $arFields['ID']);
                }
            }
        }
    }

    public static function addReturnClientTask($arFields)
    {
        $arDeal = \SB\Deals::getDealData($arFields['ID']);
        if (
            $arDeal['COMPANY_ID']
            && self::$dealBeforeUpdate['STAGE_ID'] != $arDeal['STAGE_ID']
            && strpos($arDeal['STAGE_ID'], 'WON') !== false
        ) {
            $arCompany = \SB\Company::getCompanyData($arDeal['COMPANY_ID']);
            Loader::includeModule('tasks');

            if ($arCompany['UF_CRM_1720598435344']) {
                $newTaskFields['TITLE'] = 'Успешная сделка по возвратному клиенту - ' . $arCompany['TITLE'];
                $newTaskFields['UF_CRM_TASK'] = ['D_' . $arFields['ID'], 'CO_' . $arCompany['ID']];
                $newTaskFields['CREATED_BY'] = \SB\Defines::MANAGER_KK_ID;
                $newTaskFields['RESPONSIBLE_ID'] = \SB\Defines::MANAGER_KK_ID;
                $newTaskFields['AUDITORS'] = [
                    32, // Александр Пименов
                    \SB\Users::getUserDepartmentHeadId($arDeal['ASSIGNED_BY_ID'])
                ];
                $obTask = new \CTasks(false);
                $obTask->Add($newTaskFields, array('USER_ID' => 1));
            }
        }

        //Закрываем все задачи при завершении сделки
        $stagesToClose = array_merge(
            \SB\Deals::getCloseStagesList(\SB\Defines::DEAL_SALE_CATEGORY_ID),
            \SB\Deals::getCloseStagesList(\SB\Defines::DEAL_HR_CATEGORY_ID),
            \SB\Deals::getCloseStagesList(\SB\Defines::DEAL_TENDER_CATEGORY_ID),
            \SB\Deals::getCloseStagesList(\SB\Defines::DEAL_FIRST_STAGE_ID)
        );
        if (
            self::$dealBeforeUpdate['STAGE_ID'] != $arDeal['STAGE_ID']
            && array_key_exists($arDeal['STAGE_ID'], $stagesToClose)
        ) {
            $rsTasks = \CTasks::GetList(
                ['ID' => 'ASC'],
                [
                    "UF_CRM_TASK" => 'D_' . $arFields['ID'],
                    "CHECK_PERMISSIONS" => 'N',
                    "!REAL_STATUS" => 5,
                ],
                ['ID', 'UF_CRM_TASK', 'TITLE']
            );

            while ($arTask = $rsTasks->fetch()) {
                \SB\Handler\Tasks::$autoClose = true;
                $oTask = \CTaskItem::getInstance($arTask['ID'], 1);
                try {
                    $oTask->complete();
                } catch (TasksException $e) {

                }
                \SB\Handler\Tasks::$autoClose = false;
            }
        }

        if (
            self::$dealBeforeUpdate['ASSIGNED_BY_ID'] != $arDeal['ASSIGNED_BY_ID']
            && $arDeal['LEAD_ID'] > 0
        ) {
            $observersIds = \Bitrix\Crm\Observer\ObserverManager::getEntityObserverIDs(\CCrmOwnerType::Lead, intval($arDeal['LEAD_ID']));
            $observersIds[] = $arDeal['ASSIGNED_BY_ID'];
            $newRopId = \SB\Users::getUserDepartmentHeadId(intval($arDeal['ASSIGNED_BY_ID']));
            if ($newRopId) {
                $observersIds[] = $newRopId;
            }
            $observersIds[] = 199;
            $observersIds = array_unique($observersIds);
            \Bitrix\Crm\Observer\ObserverManager::registerBulk($observersIds, \CCrmOwnerType::Lead, intval($arDeal['LEAD_ID']));
            \Bitrix\Crm\Observer\ObserverManager::unregister(self::$dealBeforeUpdate['ASSIGNED_BY_ID'], \CCrmOwnerType::Lead, intval($arDeal['LEAD_ID']));
            $oldRopId = \SB\Users::getUserDepartmentHeadId(intval(self::$dealBeforeUpdate['ASSIGNED_BY_ID']));
            if ($oldRopId) {
                \Bitrix\Crm\Observer\ObserverManager::unregister($oldRopId, \CCrmOwnerType::Lead, intval($arDeal['LEAD_ID']));
            }
        }
    }

    public static function OnBeforeDealMoveToCategory($event)
    {
        global $APPLICATION, $USER;
        $parameters = $event->getParameters();
        $arDeal = \SB\Deals::getDealData($parameters['id']);
        // для воронки телемаркетинга запрещаем менять воронку сделки всем кроме админов и руководителей отдела
        if (
            $arDeal['CATEGORY_ID'] == \SB\Defines::DEAL_TELEMARKETING_CATEGORY_ID
            && $parameters['categoryId'] != $arDeal['CATEGORY_ID']
            && !\SB\Users::hasExtendedCrmRights()
        ) {
            $message = 'Менять вороку сделки может только руководитель отдела';
            $parameters['RESULT_MESSAGE'] = $message;

            \CModule::IncludeModule('im');
            $arMessageFields = array(
                "TO_USER_ID" => $USER->GetId(),
                "FROM_USER_ID" => 0,
                "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                "NOTIFY_MODULE" => "im",
                "NOTIFY_TAG" => "",
                "NOTIFY_EVENT" => "default",
                "NOTIFY_MESSAGE" => $message,
            );
            \CIMNotify::Add($arMessageFields);

            $eventResult = new \Bitrix\Main\Entity\EventResult(\Bitrix\Main\EventResult::ERROR);
            $eventResult->setErrors([$message]);
            return $eventResult;
        }
    }

    public static function OnBeforeCrmDealUpdate(&$arFields)
    {
        global $APPLICATION, $USER, $DB;

        $arDeal = \SB\Deals::getDealData($arFields['ID']);
        self::$dealBeforeUpdate = $arDeal;

        $rsComIds = $DB->Query('SELECT * FROM b_crm_deal_contact  WHERE DEAL_ID=' . intval($arFields['ID']));
        self::$dealBeforeUpdateContactsIds = [];
        if ($arComId = $rsComIds->fetch()) {
            self::$dealBeforeUpdateContactsIds[intval($arComId['CONTACT_ID'])] = intval($arComId['CONTACT_ID']);
        }

        // Если у сделки нет активности в виде дел или задач, то запрещаем ее изменять
        if (
            $arFields['STAGE_ID']
            && $arFields['STAGE_ID'] != $arDeal['STAGE_ID']
            && $arDeal['CATEGORY_ID'] == 0
            && strpos($arFields['STAGE_ID'], 'WON') === false
            && strpos($arFields['STAGE_ID'], 'LOSE') === false
        ) {
            $rsActivities = \CCrmActivity::GetList(
                ['ID' => 'DESC'],
                [
                    'BINDINGS' => [[
                        'OWNER_ID' => $arFields['ID'],
                        'OWNER_TYPE_ID' => 2 // \CCrmOwnerType::Deal не работает, потому что Битрикс
                    ]],
                    '!COMPLETED' => 'Y',
                ],
                false,
                false,
                ['PROVIDER_TYPE_ID', 'ASSOCIATED_ENTITY_ID'] // 'ASSOCIATED_ENTITY_ID'
            );
            while ($activity = $rsActivities->Fetch()) {
                if ($activity['PROVIDER_TYPE_ID'] == 'TODO' || $activity['PROVIDER_TYPE_ID'] == 'TASKS_TASK') {
                    $arActivities[] = $activity['ASSOCIATED_ENTITY_ID'];
                }
            }
            if (empty($arActivities)) {
                $message = 'Для смены стадии сделки необходимо создать дело или задачу по сделке!';
                if (\CModule::IncludeModule('im')) {
                    $arMessageFields = array(
                        "TO_USER_ID" => $USER->GetID(),
                        "FROM_USER_ID" => 0,
                        "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                        "NOTIFY_MODULE" => "im",
                        "NOTIFY_TAG" => "",
                        "NOTIFY_EVENT" => "default",
                        "NOTIFY_MESSAGE" => $message,
                    );
                    \CIMNotify::Add($arMessageFields);
                }
                $arFields['RESULT_MESSAGE'] = $message;
                $APPLICATION->ThrowException($message);
                return false;
            }
        }

        if (
            array_key_exists('ASSIGNED_BY_ID', $arFields)
            && $arFields['ASSIGNED_BY_ID'] != $arDeal['ASSIGNED_BY_ID']
            && $arFields['ASSIGNED_BY_ID'] != $arDeal['UF_CRM_642D664F3BB57']
            && !\SB\Users::hasExtendedCrmRights()
            && \SB\Users::isUserFromSaleDepartment($arDeal['ASSIGNED_BY_ID'])
            && time() - strtotime($arDeal['DATE_CREATE']) >= 120
        ) {
            $message = 'Менять ответсвенного в сделке могут только руководители отдела и администраторы';
            \CModule::IncludeModule('im');
            $arMessageFields = array(
                "TO_USER_ID" => $USER->GetId(),
                "FROM_USER_ID" => 0,
                "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                "NOTIFY_MODULE" => "im",
                "NOTIFY_TAG" => "",
                "NOTIFY_EVENT" => "default",
                "NOTIFY_MESSAGE" => $message,
            );
            \CIMNotify::Add($arMessageFields);

            unset($arFields['ASSIGNED_BY_ID']);
        }

        // Если у компании есть тег "ТОП-клиент", то добавляем тег "ТОП-продажа"
        $isDealStageWon = (strpos($arFields['STAGE_ID'], 'WON') !== false ? true : false);
        if ($isDealStageWon) {
            $companyId = array_key_exists('COMPANY_ID', $arFields) ? $arFields['COMPANY_ID'] : $arDeal['COMPANY_ID'];
            if ($companyId) {
                $tagTopClientId = 747;
                $tagTopSaleId = 760;
                $arCompany = \SB\Company::getCompanyData($companyId);
                if (is_array($arCompany['UF_TAG']) && in_array($tagTopClientId, $arCompany['UF_TAG'])) {
                    array_push($arCompany['UF_TAG'], $tagTopSaleId);
                    $arCompany['UF_TAG'] = array_unique($arCompany['UF_TAG']);
                    $GLOBALS['USER_FIELD_MANAGER']->Update('CRM_COMPANY', $companyId, ['UF_TAG' => $arCompany['UF_TAG']]);
                }
            }
        }

        if (
            $arFields['STAGE_ID']
            && $arFields['STAGE_ID'] != $arDeal['STAGE_ID']
            && in_array($arFields['STAGE_ID'], ['UC_7UG3YJ', 'UC_GIR5LQ', 'UC_79RSI9', 'UC_0GA79Q', 'UC_ZZQEZ9'])
        ) {
            $contactId = array_key_exists('CONTACT_ID', $arFields) ? $arFields['CONTACT_ID'] : $arDeal['CONTACT_ID'];
            $companyId = array_key_exists('COMPANY_ID', $arFields) ? $arFields['COMPANY_ID'] : $arDeal['COMPANY_ID'];

            $arNeedFeelFields = [];
            if ($companyId) {
                $arCompany = \SB\Company::getCompanyData($companyId);
                $arNeedFeelFields = \SB\Company::checkFields($arCompany);
                if (!empty($arNeedFeelFields) && intval($arCompany['UF_PARENT_COMPANY'])) {
                    $arParentCompany = \SB\Company::getCompanyData(intval($arCompany['UF_PARENT_COMPANY']));
                    $arNeedFeelFields = \SB\Company::checkFields($arParentCompany, 'Родительская компания');
                }
            } else {
                if (empty($arCompany['PHONE'])) {
                    $arNeedFeelFields[] = 'Компания (добавить в сделку)';
                }
            }

            if ($contactId) {
                $arContact = \SB\Contacts::getContactData($contactId);
                if (empty($arContact['FULL_NAME'])) {
                    $arNeedFeelFields[] = 'Контакт: ФИО';
                }

                if (empty($arContact['EMAIL']) && empty($arContact['PHONE'])) {
                    $arNeedFeelFields[] = 'Контакт: E-mail или телефон';
                }

                if (empty($arContact['POST'])) {
                    $arNeedFeelFields[] = 'Контакт: Должность';
                }
            }

            if ($arNeedFeelFields) {
                $message = 'Для смены стадии сделки необходимо заполнить поля контактов и компаний: ' . implode(', ', $arNeedFeelFields);
                $arFields['RESULT_MESSAGE'] = $message;

                \CModule::IncludeModule('im');
                $arMessageFields = array(
                    "TO_USER_ID" => $USER->GetId(),
                    "FROM_USER_ID" => 0,
                    "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                    "NOTIFY_MODULE" => "im",
                    "NOTIFY_TAG" => "",
                    "NOTIFY_EVENT" => "default",
                    "NOTIFY_MESSAGE" => $message,
                );
                \CIMNotify::Add($arMessageFields);

                $APPLICATION->ThrowException($message);
                return false;
            }
        }

        if ($arFields['ASSIGNED_BY_ID'] && $arFields['ASSIGNED_BY_ID'] != $arDeal['ASSIGNED_BY_ID'] && intval($arDeal["LEAD_ID"])) {
            $observersIds = \Bitrix\Crm\Observer\ObserverManager::getEntityObserverIDs(\CCrmOwnerType::Lead, intval($arDeal["LEAD_ID"]));
            $observersIds[] = $arFields['ASSIGNED_BY_ID'];
            $observersIds = array_unique($observersIds);
            \Bitrix\Crm\Observer\ObserverManager::registerBulk($observersIds, \CCrmOwnerType::Lead, intval($arDeal["LEAD_ID"]));
        }

        // запрет закрытия сделок менеджерами
        if (
            $arFields['STAGE_ID']
            && $arFields['STAGE_ID'] != $arDeal['STAGE_ID']
        ) {
            $arStages = \SB\Deals::getStagesList($arDeal['CATEGORY_ID']);
            $closeStagesIds = [];
            $skipedWonStage = false;
            foreach ($arStages as $stageId => $stageName) {
                if ($stageId == 'WON' || $stageId == 'C6:WON') {
                    $skipedWonStage = true;
                }

                if ($skipedWonStage) {
                    $closeStagesIds[] = $stageId;
                }
            }

            if (
                in_array($arFields['STAGE_ID'], $closeStagesIds)
                && !\SB\Users::hasExtendedCrmRights()
            ) {
                $message = 'Закрывать сделку может только руководитель отдела';
                $arFields['RESULT_MESSAGE'] = $message;

                \CModule::IncludeModule('im');
                $arMessageFields = array(
                    "TO_USER_ID" => $USER->GetId(),
                    "FROM_USER_ID" => 0,
                    "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                    "NOTIFY_MODULE" => "im",
                    "NOTIFY_TAG" => "",
                    "NOTIFY_EVENT" => "default",
                    "NOTIFY_MESSAGE" => $message,
                );
                \CIMNotify::Add($arMessageFields);

                $APPLICATION->ThrowException($message);
                return false;
            }
        }

        // проброс компании в задачу сделки
        if ($arFields["COMPANY_ID"] && $arFields["COMPANY_ID"] != $arDeal["COMPANY_ID"]) {
            \Bitrix\Main\Loader::includeModule('tasks');
            $rsTasks = \CTasks::GetList(
                ['ID' => 'ASC'],
                [
                    "UF_CRM_TASK" => 'D_' . $arFields['ID'],
                    "CHECK_PERMISSIONS" => 'N',
                ],
                ['ID', 'UF_CRM_TASK', 'TITLE']
            );
            while ($taskData = $rsTasks->fetch()) {
                if (!in_array('CO_' . $arFields["COMPANY_ID"], $taskData['UF_CRM_TASK'])) {
                    $taskData['UF_CRM_TASK'][] = 'CO_' . $arFields["COMPANY_ID"];

                    $obTask = new \CTasks(false);
                    $obTask->Update($taskData['ID'], ['UF_CRM_TASK' => $taskData["UF_CRM_TASK"]], array('USER_ID' => 1));
                }
            }
        }

        if ($arDeal['UF_CRM_RESPONSIBLE_MANAGER'] > 0 && ((time() - strtotime($arDeal['DATE_CREATE'])) < 60)) {
            unset($arFields['ASSIGNED_BY_ID']);
        }
    }

    public static function OnContact_checkDuplicates(&$arFields)
    {
        global $APPLICATION, $USER;

        if (
            strpos($_SERVER['REQUEST_URI'], 'crm.entity.merger') !== false
            || strpos($_SERVER['REQUEST_URI'], 'crm.api.entity.mergeBatch') !== false
            || self::$cronSearchDuplicates !== false
        ) {
            return;
        }

        $phone = [];
        $email = [];

        $isPhone = false;
        $isEmail = false;


        $CLIENT_DATA = $_POST['CLIENT_DATA'];
        if ($CLIENT_DATA) {
            $CLIENT_DATA = json_decode($CLIENT_DATA, true);
            $AR_COMPANY_DATA = $CLIENT_DATA['COMPANY_DATA'];
            foreach ($AR_COMPANY_DATA as $COMPANY_DATA) {
                $arRequisite = $COMPANY_DATA['requisites'];
                $arMultiField = [];
                foreach ($COMPANY_DATA['multifields'] as $multifieldsData) {
                    $type = $multifieldsData['TYPE_ID'];
                    $arMultiField[$type][] = $multifieldsData;
                }
                $resultCheck = [];

                $arFieldsCompany = [
                    'ID' => $COMPANY_DATA['id'] ?? 0,
                ];

                self::checkCompanyDupRequisiteAndMultiField($arRequisite, $arMultiField, $arFieldsCompany, $resultCheck);

                if ($resultCheck['HAS_DUP'] && $resultCheck['MESSAGE']) {
                    $message = $resultCheck['MESSAGE'];
                    self::$dealError[] = [
                        'TYPE' => 'COMPANY_DUP',
                        'MSG' => $message
                    ];
                    if (\CModule::IncludeModule('im')) {
                        $arMessageFields = array(
                            "TO_USER_ID" => $USER->GetID(),
                            "FROM_USER_ID" => 0,
                            "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                            "NOTIFY_MODULE" => "im",
                            "NOTIFY_TAG" => "",
                            "NOTIFY_EVENT" => "default",
                            "NOTIFY_MESSAGE" => $message,
                        );
                        \CIMNotify::Add($arMessageFields);
                    }
                    $arFields['RESULT_MESSAGE'] = $message;
                    $APPLICATION->ThrowException($message);
                    return false;
                }
            }
        }

        $FM = $arFields['FM'];
        foreach ($FM['PHONE'] as $data) {
            $phoneValue = $result = preg_replace('/[^0-9,.]/', '', $data['VALUE']);
            if (strlen($result) > 10) {
                $phoneValue = substr($phoneValue, (strlen($phoneValue) - 10));
            }

            if (strlen($phoneValue) == 0)
                continue;

            $phone[] = $phoneValue;
        }

        foreach ($FM['EMAIL'] as $data) {
            if (strlen($data['VALUE']) == 0)
                continue;

            $email[] = $data['VALUE'];
        }

        if ($arFields['ID']) {
            $arOldContactData = \SB\Contacts::getContactData($arFields['ID']);
            if (is_array($arOldContactData["AR_PHONE"])) {
                foreach ($arOldContactData["AR_PHONE"] as $phoneKey => $phoneValue) {
                    $phoneValue = preg_replace('/[^0-9,.]/', '', $phoneValue);
                    if (strlen($phoneValue) > 10) {
                        $phoneValue = substr($phoneValue, (strlen($phoneValue) - 10));
                    }
                    $arOldContactData["AR_PHONE"][$phoneKey] = $phoneValue;
                }
            }
            $phone = array_diff($phone, $arOldContactData["AR_PHONE"]);
            $email = array_diff($email, $arOldContactData["AR_EMAIL"]);
        }

        $result = [];
        if (count($phone) > 0) {
            $result = Contacts::findByCommunication('PHONE', $phone, $arFields['ID']);
            if (!empty($result)) {
                $isPhone = true;
            }
        }


        if (count($email) > 0 && count($result) == 0) {
            $result = Contacts::findByCommunication('EMAIL', $email, $arFields['ID']);
            if (!empty($result)) {
                $isEmail = true;
            }
        }

        $isCompany = false;
        if (count($result) == 0) {
            if (count($phone) > 0) {
                $result = Company::findByCommunication('PHONE', $phone, $arFields['ID']);
                if (!empty($result)) {
                    $isPhone = true;
                    $isCompany = true;
                }
            }
            if (count($email) > 0 && count($result) == 0) {
                $result = Company::findByCommunication('EMAIL', $email, $arFields['ID']);
                if (!empty($result)) {
                    $isEmail = true;
                    $isCompany = true;
                }
            }
        }

        if (count($result) > 0) {
            $type = '';
            if ($isPhone) {
                $type = 'телефонов';
            }
            if ($isEmail) {
                if (strlen($type) > 0) {
                    $type .= ' и ';
                }
                $type .= 'е-маилов';
            }

            $curr = array_shift($result);

            if ($isCompany) {
                $arCompany = \SB\Company::getCompanyData($curr['ID']);
                $dupName = $arCompany['TITLE'];
                $dupArray = $arCompany;
            } else {
                $arContact = \SB\Contacts::getContactData($curr['ID']);
                $dupName = $arContact['FULL_NAME'];
                $dupArray = $arContact;
            }

            $dupString = '';
            if ($isPhone && is_array($dupArray['AR_PHONE'])) {
                foreach ($phone as $phoneString) {
                    foreach ($dupArray['AR_PHONE'] as $phoneStringEx) {
                        if (
                            \Bitrix\Main\UserPhoneAuthTable::normalizePhoneNumber($phoneString) == \Bitrix\Main\UserPhoneAuthTable::normalizePhoneNumber($phoneStringEx)
                        ) {
                            $dupString = \Bitrix\Main\UserPhoneAuthTable::normalizePhoneNumber($phoneString);
                            break 2;
                        }
                    }
                }
            }
            if ($isEmail && is_array($dupArray['AR_EMAIL'])) {
                foreach ($email as $emailString) {
                    foreach ($dupArray['AR_EMAIL'] as $emailStringEx) {
                        if (trim($emailString) == trim($emailStringEx)) {
                            $dupString = $emailString;
                            break 2;
                        }
                    }
                }
            }

            $message = 'Уже существует %s %s [ID = %s] с указанными данными %s %s , ответственный - %s [%s]';
            $message = sprintf(
                $message,
                $isCompany ? 'компания' : 'контакт',
                $dupName,
                $curr['ID'],
                $type,
                $dupString,
                $curr['ASSIGNED_BY_LAST_NAME'] . ' ' . $curr['ASSIGNED_BY_NAME'],
                $curr['ASSIGNED_BY_ID']
            );

            if (\CModule::IncludeModule('im')) {
                $arMessageFields = array(
                    "TO_USER_ID" => $USER->GetID(),
                    "FROM_USER_ID" => 0,
                    "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                    "NOTIFY_MODULE" => "im",
                    "NOTIFY_TAG" => "",
                    "NOTIFY_EVENT" => "default",
                    "NOTIFY_MESSAGE" => $message,
                );
                \CIMNotify::Add($arMessageFields);
            }

            //region
            if (\SB\Users::isUserFromDepartment($curr['ASSIGNED_BY_ID'], \SB\Defines::SALE_DEPARTMENT_1_ID)
                || \SB\Users::isUserFromDepartment($curr['ASSIGNED_BY_ID'], \SB\Defines::SALE_DEPARTMENT_3_ID)
                || \SB\Users::isUserFromDepartment($curr['ASSIGNED_BY_ID'], \SB\Defines::TELEMARKETING_SALE_DEPARTMENT_ID)
            ) {
                $pesponsibleId = $curr['ASSIGNED_BY_ID'];
            } else {
                $pesponsibleId = \SB\Defines::RECEPTION_USER_ID;
            }
            $obTask = new \CTasks(false);
            $crmElem = '';
            if ($isCompany) {
                $crmElem = 'CO_' . $curr['ID'];
            } else {
                $crmElem = 'C_' . $curr['ID'];
            }

            $arFields = [
                'TITLE' => 'BigData:связаться. Повторное обращение',
                'RESPONSIBLE_ID' => $pesponsibleId,
                'UF_CRM_TASK' => [$crmElem],
            ];
            $obTask->Add($arFields, array('USER_ID' => $USER->GetID()));
            //endregion

            $arFields['RESULT_MESSAGE'] = $message;
            $APPLICATION->ThrowException($message);
            return false;
        }

        $oldNewMatrix = [
            '3316' => '3702',
            '384' => '3703',
            '440' => '3704',
            '1760' => '3705',
            '1764' => '3706',
            '3254' => '3707',
            '3555' => '3708',
            '3375' => '3709',
            '3387' => '3710',
            '3396' => '3711',
            '3315' => '3712',
            '3350' => '3713',
            '3363' => '3714',
            '3419' => '3715',
        ];
        if (is_array($arFields['UF_TAG'])) {
            foreach ($arFields['UF_TAG'] as $key => $value) {
                if ($oldNewMatrix[$value]) {
                    $arFields['UF_TAG'][$key] = $oldNewMatrix[$value];
                }
            }
        }
    }

    public static function fillTags(&$arFields)
    {
        if ($arFields['CREATED_BY_ID'] == 202) { // ИП Зорин (Skill to Lead marketing)
            $phone = '';
            $FM = $arFields['FM'];
            foreach ($FM['PHONE'] as $data) {
                $phoneValue = $result = preg_replace('/[^0-9,.]/', '', $data['VALUE']);
                if (strlen($result) > 10) {
                    $phoneValue = substr($phoneValue, (strlen($phoneValue) - 10));
                }

                if (strlen($phoneValue) == 0)
                    continue;

                $phone = $phoneValue;
                break;
            }

            $arFields['NAME'] = '';
            $arFields['SECOND_NAME'] = '';
            $arFields['LAST_NAME'] = 'Бигдата ' . ($phone ? ' - ' . $phone : '');
            $arFields['UF_CRM_1680705591'] = \SB\Defines::CRM_CONTACT_ENUM_SOURCE__BIGDATA; // Биг дата
            $arFields['UF_TAG'] = [3712]; // Биг_дата
        } elseif ($arFields['CREATED_BY_ID'] == 208) { // МирДата
            //region Настройка Мир Дата для Маркетинга https://thefirstbit.ru/workgroups/group/367/tasks/task/view/15555/
            //$arFields['UF_CRM_1680705591'] = 1012; // МирДата
            //endregion

            //region Настройка Мир Дата для Маркетинга https://thefirstbit.ru/company/personal/user/1022/tasks/task/view/19199/
            $arFields['UF_CRM_1680705591'] = \SB\Defines::CRM_CONTACT_ENUM_SOURCE__BIGDATA; // BigDATA
            //endregion
        }

        $oldNewMatrix = [
            '3316' => '3702',
            '384' => '3703',
            '440' => '3704',
            '1760' => '3705',
            '1764' => '3706',
            '3254' => '3707',
            '3555' => '3708',
            '3375' => '3709',
            '3387' => '3710',
            '3396' => '3711',
            '3315' => '3712',
            '3350' => '3713',
            '3363' => '3714',
            '3419' => '3715',
        ];
        if (is_array($arFields['UF_TAG'])) {
            foreach ($arFields['UF_TAG'] as $key => $value) {
                if ($oldNewMatrix[$value]) {
                    $arFields['UF_TAG'][$key] = $oldNewMatrix[$value];
                }
            }
        }
    }
// https://b24.crabbit.ru/crm/deal/details/48006/
// https://b24.crabbit.ru/crm/contact/details/160926/
// Спиридонов Юрий Анатольевич


    public static function OnBeforeCrmCompanyUpdate_checkResponsible(&$arFields)
    {
        global $USER, $DB;

        // запрет смены поля "Возвратный клиент" для всех кроме аддминов
        if (!$USER->IsAdmin()) {
            unset($arFields['UF_CRM_1720598435344']);
        }

        $arCompany = \SB\Company::getCompanyData($arFields['ID']);
        if (
            array_key_exists('ASSIGNED_BY_ID', $arFields)
            && $arFields['ASSIGNED_BY_ID'] != $arCompany['ASSIGNED_BY_ID']
            && !\SB\Users::hasExtendedCrmRights()
            && \SB\Users::isUserFromSaleDepartment($arCompany['ASSIGNED_BY_ID'])
        ) {
            $message = 'Менять ответсвенного в компании могут только руководители отдела и администраторы';
            \CModule::IncludeModule('im');
            $arMessageFields = array(
                "TO_USER_ID" => $USER->GetId(),
                "FROM_USER_ID" => 0,
                "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                "NOTIFY_MODULE" => "im",
                "NOTIFY_TAG" => "",
                "NOTIFY_EVENT" => "default",
                "NOTIFY_MESSAGE" => $message,
            );
            \CIMNotify::Add($arMessageFields);

            unset($arFields['ASSIGNED_BY_ID']);
        }

        self::$beforeUpdateCompanyData = $arCompany;

        $rsComIds = $DB->Query('SELECT * FROM b_crm_contact_company  WHERE COMPANY_ID=' . intval($arFields['ID']));
        $contactsIds = [];
        if ($arComId = $rsComIds->fetch()) {
            $contactsIds[] = intval($arComId['CONTACT_ID']);
        }
        self::$beforeUpdateCompanyContacts = $contactsIds;

        $rsChildCompany = \CCrmCompany::GetList(
            $arOrder = array('ID' => 'DESC'),
            $arFilter = array(
                'UF_PARENT_COMPANY' => $arFields['ID'],
                'CHECK_PERMISSIONS' => 'N',
            ),
            $arSelect = array()
        );
        $arChildCompanies = [];
        while ($arChildCompany = $rsChildCompany->Fetch()) {
            $arChildCompanies[] = $arChildCompany;
        }

        if ($arFields['UF_PARENT_COMPANY'] && $arFields['UF_PARENT_COMPANY'] != $arCompany['UF_PARENT_COMPANY']) {
            $arParentCompany = \SB\Company::getCompanyData($arFields['UF_PARENT_COMPANY']);
            if (!\SB\Users::hasExtendedCrmRights()) {
                unset($arFields['UF_PARENT_COMPANY']);
                if (\CModule::IncludeModule('im')) {
                    $arMessageFields = array(
                        "TO_USER_ID" => $USER->GetID(),
                        "FROM_USER_ID" => 0,
                        "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                        "NOTIFY_MODULE" => "im",
                        "NOTIFY_TAG" => "",
                        "NOTIFY_EVENT" => "default",
                        "NOTIFY_MESSAGE" => 'Устанавливать родительские компании могут только руководители отделов и администраторы.',
                    );
                    \CIMNotify::Add($arMessageFields);
                }
            } elseif ($arChildCompanies) {
                unset($arFields['UF_PARENT_COMPANY']);
                if (\CModule::IncludeModule('im')) {
                    $arMessageFields = array(
                        "TO_USER_ID" => $USER->GetID(),
                        "FROM_USER_ID" => 0,
                        "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                        "NOTIFY_MODULE" => "im",
                        "NOTIFY_TAG" => "",
                        "NOTIFY_EVENT" => "default",
                        "NOTIFY_MESSAGE" => 'Данная компания является родительской. Ее нельзя установить как дочернюю для другой компании',
                    );
                    \CIMNotify::Add($arMessageFields);
                }
            } elseif ($arParentCompany['UF_PARENT_COMPANY']) {
                unset($arFields['UF_PARENT_COMPANY']);
                if (\CModule::IncludeModule('im')) {
                    $arMessageFields = array(
                        "TO_USER_ID" => $USER->GetID(),
                        "FROM_USER_ID" => 0,
                        "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                        "NOTIFY_MODULE" => "im",
                        "NOTIFY_TAG" => "",
                        "NOTIFY_EVENT" => "default",
                        "NOTIFY_MESSAGE" => 'Компания, которую вы устанавливаете как родительскую, является дочерней для другой компании.',
                    );
                    \CIMNotify::Add($arMessageFields);
                }
            } elseif ($arFields['UF_PARENT_COMPANY'] == $arFields['ID']) {
                unset($arFields['UF_PARENT_COMPANY']);
                if (\CModule::IncludeModule('im')) {
                    $arMessageFields = array(
                        "TO_USER_ID" => $USER->GetID(),
                        "FROM_USER_ID" => 0,
                        "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                        "NOTIFY_MODULE" => "im",
                        "NOTIFY_TAG" => "",
                        "NOTIFY_EVENT" => "default",
                        "NOTIFY_MESSAGE" => 'Нельзя устанавливать для компании в качестве родительской эту же компанию',
                    );
                    \CIMNotify::Add($arMessageFields);
                }
            }
        }

        $parentId = intval(array_key_exists('UF_PARENT_COMPANY', $arFields) ? $arFields['UF_PARENT_COMPANY'] : $arCompany['UF_PARENT_COMPANY']);
        if ($parentId && $parentId != $arFields['ID']) {
            $arParentCompany = \SB\Company::getCompanyData($parentId);
            $assignedById = intval(array_key_exists('ASSIGNED_BY_ID', $arFields) ? $arFields['ASSIGNED_BY_ID'] : $arCompany['ASSIGNED_BY_ID']);
            if ($arParentCompany['ASSIGNED_BY_ID'] && $assignedById != $arParentCompany['ASSIGNED_BY_ID']) {
                if (\CModule::IncludeModule('im')) {
                    $arMessageFields = array(
                        "TO_USER_ID" => $USER->GetID(),
                        "FROM_USER_ID" => 0,
                        "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                        "NOTIFY_MODULE" => "im",
                        "NOTIFY_TAG" => "",
                        "NOTIFY_EVENT" => "default",
                        "NOTIFY_MESSAGE" => 'Ответсвенным за компанию установлен сотрудник, ответственный за родительскую компанию "' . $arParentCompany['TITLE'] . '".',
                    );
                    \CIMNotify::Add($arMessageFields);
                }

                $arFields['ASSIGNED_BY_ID'] = $arParentCompany['ASSIGNED_BY_ID'];
            } elseif (!$arParentCompany) {
                $arFields['UF_PARENT_COMPANY'] = false;
            }

            $UF_CRM_1697021221741 = array_key_exists('UF_CRM_1697021221741', $arFields) ? $arFields['UF_CRM_1697021221741'] : $arCompany['UF_CRM_1697021221741'];
            $UF_CRM_1720598435344 = array_key_exists('UF_CRM_1720598435344', $arFields) ? $arFields['UF_CRM_1720598435344'] : $arCompany['UF_CRM_1720598435344'];
            if ($UF_CRM_1697021221741 != $arParentCompany['UF_CRM_1697021221741']) {
                $arFields['UF_CRM_1697021221741'] = $arParentCompany['UF_CRM_1697021221741'];
            }
            if ($UF_CRM_1720598435344 != $arParentCompany['UF_CRM_1720598435344']) {
                $arFields['UF_CRM_1720598435344'] = $arParentCompany['UF_CRM_1720598435344'];
            }
        }
    }

    static array $cacheDataFunction_OnAfterCrmCompanyUpdate = [];

    public static function OnAfterCrmCompanyUpdate(&$arFields)
    {
        global $USER, $DB;

        $arCompany = \SB\Company::getCompanyData($arFields['ID']);
        if ($arCompany['ASSIGNED_BY_ID'] != self::$beforeUpdateCompanyData['ASSIGNED_BY_ID']) {
            \SB\Company::delegate($arCompany['ID'], $arCompany['ASSIGNED_BY_ID'], self::$beforeUpdateCompanyData['ASSIGNED_BY_ID']);
        }

        $arParentCompany = [];
        if ($arCompany['UF_PARENT_COMPANY']) {
            $arParentCompany = \SB\Company::getCompanyData($arCompany['UF_PARENT_COMPANY']);
        }

        $rsChildCompany = \CCrmCompany::GetList(
            $arOrder = array('ID' => 'DESC'),
            $arFilter = array(
                'UF_PARENT_COMPANY' => $arFields['ID'],
                'CHECK_PERMISSIONS' => 'N',
            ),
            $arSelect = array()
        );
        $obCompany = new \CCrmCompany();
        while ($arChildCompany = $rsChildCompany->Fetch()) {
            if ($arChildCompany['ID'] == $arFields['ID']) {
                continue;
            }
            if (
                intval($arChildCompany['UF_CRM_1697021221741']) != intval($arCompany['UF_CRM_1697021221741'])
                || intval($arChildCompany['UF_CRM_1720598435344']) != intval($arCompany['UF_CRM_1720598435344'])
            ) {
                $arChildCompanyFields = [
                    'UF_CRM_1697021221741' => $arCompany['UF_CRM_1697021221741'],
                    'UF_CRM_1720598435344' => $arCompany['UF_CRM_1720598435344'], // Возвратный клиент
                ];
                $obCompany->Update($arChildCompany['ID'], $arChildCompanyFields);
            }
        }

        $rsComIds = $DB->Query('SELECT * FROM b_crm_contact_company  WHERE COMPANY_ID=' . intval($arFields['ID']));
        $contactsIds = [];
        if ($arComId = $rsComIds->fetch()) {
            $contactsIds[] = intval($arComId['CONTACT_ID']);
        }
        $newContacts = array_diff($contactsIds, self::$beforeUpdateCompanyContacts);
        if ($newContacts && is_array($newContacts)) {
            foreach ($newContacts as $newContactId) {
                $arCompany = \CCrmCompany::GetById($arFields['ID'], false);
                $arContact = \CCrmContact::GetById($newContactId, false);
                if ($arCompany['ASSIGNED_BY_ID'] != $arContact['ASSIGNED_BY_ID']) {
                    \SB\Contacts::delegate($newContactId, $arCompany['ASSIGNED_BY_ID'], $arContact['ASSIGNED_BY_ID']);
                    if (\CModule::IncludeModule('im')) {
                        $arMessageFields = array(
                            "TO_USER_ID" => $USER->GetID(),
                            "FROM_USER_ID" => 0,
                            "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                            "NOTIFY_MODULE" => "im",
                            "NOTIFY_TAG" => "",
                            "NOTIFY_EVENT" => "default",
                            "NOTIFY_MESSAGE" => 'Ответсвенным за контакт установлен сотрудник, ответственный за компанию "' . $arCompany['TITLE'] . '".',
                        );
                        \CIMNotify::Add($arMessageFields);
                    }
                }
            }
        }

        if (isset(self::$cacheDataFunction_OnAfterCrmCompanyUpdate[$arFields['ID']])) {
            return; // Если Компания уже проходила эту функцию - повторно не проверять/не изменять.
        }
        self::$cacheDataFunction_OnAfterCrmCompanyUpdate[$arFields['ID']] = 'Y';

        if (
            $arFields['REVENUE']
            && $arCompany['UF_PARENT_COMPANY']
            && $arFields['ID'] != $arCompany['UF_PARENT_COMPANY']
            && $arFields['UF_PARENT_COMPANY'] != self::$prevCompanyData['UF_PARENT_COMPANY']
        ) {
            $arParentFields = \SB\Company::getCompanyABCFields($arCompany['UF_PARENT_COMPANY']);
            $company = new \CCrmCompany(false);
            if (
                floatval($arParentFields['REVENUE']) != floatval($arParentCompany['REVENUE'])
                || floatval($arParentFields['UF_GROUP_REVENUE']) != floatval($arParentCompany['UF_GROUP_REVENUE'])
                || intval($arParentFields['UF_CRM_AMO_760363']) != intval($arParentCompany['UF_CRM_AMO_760363'])
            ) {
                $company->Update($arCompany['UF_PARENT_COMPANY'], $arParentFields);
            }
        }

        if (
            array_key_exists('UF_PARENT_COMPANY', $arFields)
            && $arFields['UF_PARENT_COMPANY'] != self::$prevCompanyData['UF_PARENT_COMPANY']
        ) {
            if ($arFields['ID'] != $arFields['UF_PARENT_COMPANY'] && intval($arFields['UF_PARENT_COMPANY'])) {
                $arParentFields = \SB\Company::getCompanyABCFields($arFields['UF_PARENT_COMPANY']);
                $company = new \CCrmCompany(false);
                if (
                    floatval($arParentFields['REVENUE']) != floatval($arParentCompany['REVENUE'])
                    || floatval($arParentFields['UF_GROUP_REVENUE']) != floatval($arParentCompany['UF_GROUP_REVENUE'])
                    || intval($arParentFields['UF_CRM_AMO_760363']) != intval($arParentCompany['UF_CRM_AMO_760363'])
                ) {
                    $company->Update($arFields['UF_PARENT_COMPANY'], $arParentFields);
                }
            }

            if (
                $arFields['ID'] != self::$prevCompanyData['UF_PARENT_COMPANY']
                && intval(self::$prevCompanyData['UF_PARENT_COMPANY'])
                && !$arCompany['UF_PARENT_COMPANY']
            ) {
                $arParentFields = \SB\Company::getCompanyABCFields(self::$prevCompanyData['UF_PARENT_COMPANY']);
                $company = new \CCrmCompany(false);
                if (
                    floatval($arParentFields['REVENUE']) != floatval($arParentCompany['REVENUE'])
                    || floatval($arParentFields['UF_GROUP_REVENUE']) != floatval($arParentCompany['UF_GROUP_REVENUE'])
                    || intval($arParentFields['UF_CRM_AMO_760363']) != intval($arParentCompany['UF_CRM_AMO_760363'])
                ) {
                    $company->Update(self::$prevCompanyData['UF_PARENT_COMPANY'], $arParentFields);
                }
            }

            //пробрасываем поле постоянный клиент в родительскую компанию
            if ($arFields['UF_PARENT_COMPANY']) {
                if (
                    $arFields['ID'] != $arFields['UF_PARENT_COMPANY']
                    && $arCompany['UF_CRM_1686820569902'] == 1559
                ) {
                    $company = new \CCrmCompany(false);
                    $fields = ["UF_CO_CONST_MANAGER" => null];
                    $company->Update($arFields['ID'], $fields);
                    if (!$arParentCompany['UF_CO_CONST_MANAGER']) {
                        $fields ["UF_CO_CONST_MANAGER"] = $arCompany['UF_CO_CONST_MANAGER'];
                        $fields ['UF_CRM_1686820569902'] = 1559; // портфельный клиент
                        $company->Update($arFields['UF_PARENT_COMPANY'], $fields);
                    }
                }
            }
        }
    }

    public static function OnBeforeCrmContactUpdate_checkResponsible(&$arFields)
    {
        global $USER, $DB;

        $arContact = \SB\Contacts::getContactData($arFields['ID']);
        if (
            array_key_exists('ASSIGNED_BY_ID', $arFields)
            && $arFields['ASSIGNED_BY_ID'] != $arContact['ASSIGNED_BY_ID']
            && !\SB\Users::hasExtendedCrmRights()
            && \SB\Users::isUserFromSaleDepartment($arContact['ASSIGNED_BY_ID'])
        ) {
            $message = 'Менять ответсвенного в контакте могут только руководители отдела и администраторы';
            \CModule::IncludeModule('im');
            $arMessageFields = array(
                "TO_USER_ID" => $USER->GetId(),
                "FROM_USER_ID" => 0,
                "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                "NOTIFY_MODULE" => "im",
                "NOTIFY_TAG" => "",
                "NOTIFY_EVENT" => "default",
                "NOTIFY_MESSAGE" => $message,
            );
            \CIMNotify::Add($arMessageFields);

            unset($arFields['ASSIGNED_BY_ID']);
        }

        $companyId = false;
        if (intval($arContact['COMPANY_ID'])) {
            $companyId = intval($arContact['COMPANY_ID']);
        } else {
            $rsComIds = $DB->Query('SELECT * FROM b_crm_contact_company WHERE CONTACT_ID=' . intval($arFields['ID']));
            if ($arComId = $rsComIds->fetch()) {
                $companyId = intval($arComId['COMPANY_ID']);
            }
        }

        self::$beforeUpdateContactCompany = $companyId;
    }

    public static function OnAfterCrmContactUpdate_checkResponsible(&$arFields)
    {
        global $DB, $USER;
        \CModule::IncludeModule('crm');

        $arContact = \SB\Contacts::getContactData($arFields['ID']);
        $companyId = false;
        if (intval($arContact['COMPANY_ID'])) {
            $companyId = intval($arContact['COMPANY_ID']);
        } else {
            $rsComIds = $DB->Query('SELECT * FROM b_crm_contact_company WHERE CONTACT_ID=' . intval($arFields['ID']));
            if ($arComId = $rsComIds->fetch()) {
                $companyId = intval($arComId['COMPANY_ID']);
            }
        }

        if (
            $companyId
            && $companyId != self::$beforeUpdateContactCompany
        ) {
            $arCompany = \CCrmCompany::GetById($companyId, false);
            $arContact = \CCrmContact::GetById($arFields['ID'], false);
            if ($arCompany['ASSIGNED_BY_ID'] != $arContact['ASSIGNED_BY_ID']) {
                \SB\Contacts::delegate($arFields['ID'], $arCompany['ASSIGNED_BY_ID'], $arContact['ASSIGNED_BY_ID']);
                if (\CModule::IncludeModule('im')) {
                    $arMessageFields = array(
                        "TO_USER_ID" => $USER->GetID(),
                        "FROM_USER_ID" => 0,
                        "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                        "NOTIFY_MODULE" => "im",
                        "NOTIFY_TAG" => "",
                        "NOTIFY_EVENT" => "default",
                        "NOTIFY_MESSAGE" => 'Ответсвенным за контакт установлен сотрудник, ответственный за компанию "' . $arCompany['TITLE'] . '".',
                    );
                    \CIMNotify::Add($arMessageFields);
                }
            }
        }
    }

    public static function OnAfterCrmAddEvent($event)
    {
        global $DB;
        if ($event instanceof \Bitrix\Main\Event) {
            $parameters = $event->getParameters();
            $id = $parameters[0];
            $arFields = $parameters[1];
            if (
                $arFields["ENTITY_TYPE"] == "CONTACT"
                && $arFields["EVENT_TEXT_1"] == "COMPANY"
            ) {
                $crmEvent = $DB->Query('SELECT * FROM b_crm_event  WHERE ID=' . $id)->fetch();
                if ($crmEvent["EVENT_NAME"] == "Добавлена связь") {
                    $contactID = intval($arFields["ENTITY_ID"]);
                    $companyId = intval($arFields["EVENT_TEXT_2"]);
                    if ($contactID && $companyId) {
                        $arCompany = \CCrmCompany::GetById($companyId, false);
                        $arContact = \CCrmContact::GetById($contactID, false);
                        if ($arCompany && $arCompany['ASSIGNED_BY_ID'] != $arContact['ASSIGNED_BY_ID']) {
                            \SB\Contacts::delegate($contactID, $arCompany['ASSIGNED_BY_ID'], $arContact['ASSIGNED_BY_ID']);
                            if (\CModule::IncludeModule('im')) {
                                $arMessageFields = array(
                                    "TO_USER_ID" => $crmEvent["CREATED_BY_ID"],
                                    "FROM_USER_ID" => 0,
                                    "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                                    "NOTIFY_MODULE" => "im",
                                    "NOTIFY_TAG" => "",
                                    "NOTIFY_EVENT" => "default",
                                    "NOTIFY_MESSAGE" => 'Ответсвенным за контакт установлен сотрудник, ответственный за компанию "' . $arCompany['TITLE'] . '".',
                                );
                                \CIMNotify::Add($arMessageFields);
                            }
                        }
                    }
                }
            }
        }
    }

    public static function OnCompanyUpdate(&$arFields)
    {
        if (self::$companyUpdate === false) {
            return;
        }

        global $APPLICATION, $USER;

        if (
            strpos($_SERVER['REQUEST_URI'], 'crm.entity.merger') !== false
            || strpos($_SERVER['REQUEST_URI'], 'crm.api.entity.mergeBatch') !== false
            || self::$cronSearchDuplicates !== false
        ) {
            return;
        }

        if (
            strpos($_SERVER['REQUEST_URI'], 'crm.deal.details') !== false
            || strpos($_SERVER['REQUEST_URI'], 'crm.lead.details') !== false
            || strpos($_SERVER['REQUEST_URI'], 'crm.contact.details') !== false
        ) {
            $CLIENT_DATA = $_POST['CLIENT_DATA'];
            $CLIENT_DATA = json_decode($CLIENT_DATA, true);
            $AR_COMPANY_DATA = $CLIENT_DATA['COMPANY_DATA'];
            foreach ($AR_COMPANY_DATA as $COMPANY_DATA) {
                $arRequisite = $COMPANY_DATA['requisites'];
                $arMultiField = [];
                foreach ($COMPANY_DATA['multifields'] as $multifieldsData) {
                    $type = $multifieldsData['TYPE_ID'];
                    $arMultiField[$type][] = $multifieldsData;
                }
                $resultCheck = [];
                self::checkCompanyDupRequisiteAndMultiField($arRequisite, $arMultiField, $arFields, $resultCheck);

                if ($resultCheck['HAS_DUP'] && $resultCheck['MESSAGE']) {
                    $message = $resultCheck['MESSAGE'];
                    self::$dealError[] = [
                        'TYPE' => 'COMPANY_DUP',
                        'MSG' => $message
                    ];
                    if (\CModule::IncludeModule('im')) {
                        $arMessageFields = array(
                            "TO_USER_ID" => $USER->GetID(),
                            "FROM_USER_ID" => 0,
                            "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                            "NOTIFY_MODULE" => "im",
                            "NOTIFY_TAG" => "",
                            "NOTIFY_EVENT" => "default",
                            "NOTIFY_MESSAGE" => $message,
                        );
                        \CIMNotify::Add($arMessageFields);
                    }
                    $arFields['RESULT_MESSAGE'] = $message;
                    $APPLICATION->ThrowException($message);
                    return false;
                }
            }
        }

        self::checkCompanyDupRequisiteAndMultiField($_POST['REQUISITES'], $arFields['FM'], $arFields, $resultCheck);
        if ($resultCheck['HAS_DUP'] && $resultCheck['MESSAGE']) {
            $message = $resultCheck['MESSAGE'];
            if (\CModule::IncludeModule('im')) {
                $arMessageFields = array(
                    "TO_USER_ID" => $USER->GetID(),
                    "FROM_USER_ID" => 0,
                    "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                    "NOTIFY_MODULE" => "im",
                    "NOTIFY_TAG" => "",
                    "NOTIFY_EVENT" => "default",
                    "NOTIFY_MESSAGE" => $message,
                );
                \CIMNotify::Add($arMessageFields);
            }
            $arFields['RESULT_MESSAGE'] = $message;
            $APPLICATION->ThrowException($message);
            return false;
        }

        $reqName = '';
        $arCompany = $arFields;
        self::$prevCompanyData = \SB\Company::getCompanyData($arFields['ID']);
        if ($arFields['ID']) {
            $arCompany = self::$prevCompanyData;
        }
        if ($arCompany['RQ_COMPANY_NAME'] || $reqName) {
            $arFields['TITLE'] = $reqName ? $reqName : $arCompany['RQ_COMPANY_NAME'];
        }
        $parentCompanyId = array_key_exists('UF_PARENT_COMPANY', $arFields) ? $arFields['UF_PARENT_COMPANY'] : $arCompany['UF_PARENT_COMPANY'];
        $status = array_key_exists('UF_CRM_1686820569902', $arFields) && (\SB\Users::hasExtendedCrmRights() || self::$updateFromCode) ? $arFields['UF_CRM_1686820569902'] : $arCompany['UF_CRM_1686820569902'];
        $arFields['UF_MAIN_DEP'] = $parentCompanyId ? 0 : 1;
        $arFields['UF_CRM_1686820569902'] = $status ? $status : 1558;

        //проверка первого номера телефона на добавление нового или изменение измеющегося
        //и определение по нему часового пояса
        if (!empty($arFields['FM']['PHONE'])) {
            $updateTimeZone = false;
            if ($arCompany) {
                //проверяем изменение номера
                $entityType = \CCrmOwnerType::Company;
                //получаем старую инфу о телефонах
                $oldData['FM'] = \SB\Defines::getCrmMultiFieldForEntityElement($entityType, $arCompany['ID']);
                if (!empty($oldData['FM']['PHONE'])) {
                    $firstPhone = reset($oldData['FM']['PHONE']);

                    if ($firstPhone['ID'] && $firstPhone['VALUE']) {
                        //если номера удалён или изменён
                        if (
                            !isset($arFields['FM']['PHONE'][$firstPhone['ID']]) ||
                            isset($arFields['FM']['PHONE'][$firstPhone['ID']]) && $arFields['FM']['PHONE'][$firstPhone['ID']]['VALUE'] != $firstPhone['VALUE']
                        ) {

                            $updateTimeZone = true;
                        }
                    }
                } else {
                    $updateTimeZone = true;
                }
            } else {
                $updateTimeZone = true;
            }

            if ($updateTimeZone) {
                $phoneForTimezone = false;
                //берём первый непустой номер
                foreach ($arFields['FM']['PHONE'] as $arPhone) {
                    if ($arPhone['VALUE']) {
                        $phoneForTimezone = $arPhone['VALUE'];
                        break;
                    }
                }
                if ($phoneForTimezone) {
                    //обновляем временную зону по первому номеру из нового массива телефонов
                    try {
                        $timezone = \SB\Dadata\General::getPhone_timezone($phoneForTimezone);
                    } catch (Exception $e) {
                    }
                    if ($timezone) {
                        $timezone_prop_enumId = \SB\Defines::getUfListValueEnumIdByValue($timezone, 'UF_PHONE_TIMEZONE');
                        if ($timezone_prop_enumId) $arFields['UF_PHONE_TIMEZONE'] = $timezone_prop_enumId;
                    }
                }
            }
        }

        if (
            array_key_exists('UF_CO_CONST_MANAGER', $arFields)
            && $arFields['UF_CO_CONST_MANAGER'] != $arCompany['UF_CO_CONST_MANAGER']
            && !\SB\Users::hasExtendedCrmRights()
            && \SB\Users::isUserFromSaleDepartment($USER->GetId())
        ) {
            $message = 'Менять/устанавливать поле "Постоянный менеджер" в компании могут только руководители отдела и администраторы';
            \CModule::IncludeModule('im');
            $arMessageFields = array(
                "TO_USER_ID" => $USER->GetId(),
                "FROM_USER_ID" => 0,
                "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                "NOTIFY_MODULE" => "im",
                "NOTIFY_TAG" => "",
                "NOTIFY_EVENT" => "default",
                "NOTIFY_MESSAGE" => $message,
            );
            \CIMNotify::Add($arMessageFields);

            unset($arFields['UF_CO_CONST_MANAGER']);
        }
    }

    public static function checkCompanyDupRequisiteAndMultiField($arRequisite, $arMultiField, &$arFields, &$resultCheck = [])
    {
        $phone = [];
        $email = [];

        $isPhone = false;
        $isEmail = false;
        $isInn = false;

        $FM = $arMultiField;
        foreach ($FM['PHONE'] as $data) {
            $phoneValue = preg_replace('/[^0-9,.]/', '', $data['VALUE']);
            if (strlen($phoneValue) > 10) {
                $phoneValue = substr($phoneValue, (strlen($phoneValue) - 10));
            }
            if (strlen($phoneValue) == 0)
                continue;

            $phone[] = $phoneValue;
        }
        foreach ($FM['EMAIL'] as $data) {
            if (strlen($data['VALUE']) == 0)
                continue;

            $email[] = $data['VALUE'];
        }
        $result = [];


        $entityRequisites = [];
        $entityBankDetails = [];
        $REQUISITES = [];
        if (isset($arRequisite) && is_array($arRequisite)) {
            \Bitrix\Crm\EntityRequisite::intertalizeFormData(
                $arRequisite,
                \CCrmOwnerType::Company,
                $entityRequisites,
                $entityBankDetails
            );
            foreach ($entityRequisites as $requestData) {
                $item = [];
                $innValue = $requestData['fields']['RQ_INN'];
                if (strlen($innValue) > 0) {
                    $item['RQ_INN'] = $innValue;
                }
                $kppValue = $requestData['fields']['RQ_KPP'];
                if (strlen($kppValue) > 0) {
                    $item['RQ_KPP'] = $kppValue;
                }

                if (
                    $item['RQ_INN']
                    && $requestData['fields']['ENTITY_ID'] == $arFields['ID']
                    && !in_array($arFields['ID'], self::$disabledToUpdateRevenueCompanyIds)
                ) {
                    //получаем оборот текущей компании из Dadata по ИНН
                    try {
                        $arCompanyDataFields = \SB\Dadata\General::getCompanyDataFields($item['RQ_INN']);
                        $companyRevenue = $arCompanyDataFields['revenue'];
                    } catch (\Exception $e) {
                        $companyRevenue = false;
                    }

                    $arAbcFields = \SB\Company::getCompanyABCFields($arFields['ID'], $companyRevenue);
                    $arFields = array_merge($arFields, $arAbcFields);

                    $arFields[\SB\Defines::COMPANY_PROP_REGION_UF_CODE] = \SB\Company::getCompanyRegionEnumId($arCompanyDataFields['region']); //свойство компании "Регион"
                    $arFields[\SB\Defines::COMPANY_PROP_CITY_STRING_UF_CODE] = $arCompanyDataFields['city']; //свойство компании "Город"
                    $arFields[\SB\Defines::COMPANY_PROP_DIRECTOR_FIO_UF_CODE] = $arCompanyDataFields['directorFio']; //свойство компании "ФИО руководителя"
                    $arFields[\SB\Defines::COMPANY_PROP_ORGANIZATION_STATUS_UF_CODE] = \SB\Company::getCompanyOrganizationStatusEnumId($arCompanyDataFields['organizationStatus']); //свойство компании "Статус организации"
                    $arFields[\SB\Defines::COMPANY_PROP_ACTIVITIES_TYPES_UF_CODE] = \SB\Company::getCompanyActivitiesTypesEnumId($arCompanyDataFields['okved']); //свойство компании "Виды деятельности"
                    $arFields[\SB\Defines::COMPANY_PROP_ACTIVITIES_TYPE_STRING_UF_CODE] = \SB\Company::getCompanyActivitiesTypeName($arCompanyDataFields['okved'], $arCompanyDataFields['okveds']); //свойство компании "Виды деятельности"
                    $arFields[\SB\Defines::COMPANY_PROP_AUTHORIZED_CAPITAL_UF_CODE] = $arCompanyDataFields['authorizedCapital']; //свойство компании "УК"

                    self::$disabledToUpdateRevenueCompanyIds[] = $arFields['ID'];
                }

                if (count($item) > 0) {
                    $REQUISITES[] = $item;
                }
            }
        }

        if ($arFields['ID']) {
            $arOldCompanyData = \SB\Company::getCompanyData($arFields['ID']);
            if (is_array($arOldCompanyData["AR_PHONE"])) {
                foreach ($arOldCompanyData["AR_PHONE"] as $phoneKey => $phoneValue) {
                    $phoneValue = preg_replace('/[^0-9,.]/', '', $phoneValue);
                    if (strlen($phoneValue) > 10) {
                        $phoneValue = substr($phoneValue, (strlen($phoneValue) - 10));
                    }
                    $arOldCompanyData["AR_PHONE"][$phoneKey] = $phoneValue;
                }
            }
            $phone = array_diff($phone, $arOldCompanyData["AR_PHONE"]);
            $email = array_diff($email, $arOldCompanyData["AR_EMAIL"]);
        }

        if (count($phone) > 0) {
            $result = Company::findByCommunication('PHONE', $phone, $arFields['ID']);
            if (!empty($result)) {
                $isPhone = true;
            }
        }
        if (count($email) > 0 && count($result) == 0) {
            $result = Company::findByCommunication('EMAIL', $email, $arFields['ID']);
            if (!empty($result)) {
                $isEmail = true;
            }
        }

        if (count($REQUISITES) > 0 && count($result) == 0) {
            $result = Company::findByInn($REQUISITES, $arFields['ID']);
            if (!empty($result)) {
                $isInn = true;
            }
        }

        $isContact = false;
        if (count($result) == 0) {
            if (count($phone) > 0) {
                $result = Contacts::findByCommunication('PHONE', $phone, $arFields['ID']);
                if (!empty($result)) {
                    $isContact = true;
                    $isPhone = true;
                }
            }

            if (count($email) > 0 && count($result) == 0) {
                $result = Contacts::findByCommunication('EMAIL', $email, $arFields['ID']);
                if (!empty($result)) {
                    $isContact = true;
                    $isEmail = true;
                }
            }
        }

        if (count($result) > 0) {

            $resultCheck['HAS_DUP'] = true;

            $type = '';
            if ($isPhone) {
                $type = 'телефонов';
            }
            if ($isEmail) {
                if (strlen($type) > 0) {
                    $type .= ' и ';
                }
                $type .= 'е-маилов';
            }
            if ($isInn) {
                if (strlen($type) > 0) {
                    $type .= ' и ';
                }
                $type .= 'ИНН';
            }

            $curr = array_shift($result);

            $dupArray = [];
            if ($isContact) {
                $arContact = \SB\Contacts::getContactData($curr['ID']);
                $dupName = $arContact['FULL_NAME'];
                $dupArray = $arContact;
            } else {
                $arCompany = \SB\Company::getCompanyData($curr['ID']);
                $dupName = $arCompany['TITLE'];
                $dupArray = $arCompany;
            }

            $dupString = '';
            if ($isPhone && is_array($dupArray['AR_PHONE'])) {
                foreach ($phone as $phoneString) {
                    foreach ($dupArray['AR_PHONE'] as $phoneStringEx) {
                        if (
                            \Bitrix\Main\UserPhoneAuthTable::normalizePhoneNumber($phoneString) == \Bitrix\Main\UserPhoneAuthTable::normalizePhoneNumber($phoneStringEx)
                        ) {
                            $dupString = \Bitrix\Main\UserPhoneAuthTable::normalizePhoneNumber($phoneString);
                            break 2;
                        }
                    }
                }
            }
            if ($isEmail && is_array($dupArray['AR_EMAIL'])) {
                foreach ($email as $emailString) {
                    foreach ($dupArray['AR_EMAIL'] as $emailStringEx) {
                        if (trim($emailString) == trim($emailStringEx)) {
                            $dupString = $emailString;
                            break 2;
                        }
                    }
                }
            }

            $message = 'Уже существует %s %s [ID = %s] с указанными данными %s %s , ответственный - %s[%s]';
            $message = sprintf(
                $message,
                $isContact ? 'контакт' : 'компания',
                $dupName,
                $curr['ID'],
                $type,
                $dupString,
                $curr['ASSIGNED_BY_LAST_NAME'] . ' ' . $curr['ASSIGNED_BY_NAME'],
                $curr['ASSIGNED_BY_ID']
            );

            $resultCheck['MESSAGE'] = $message;
        }
    }

    public static function OnCompany_checkNameDuplicates(&$arFields)
    {
        global $USER;
        if ($USER->GetID() && \Bitrix\Main\Application::getInstance()->getContext()->getRequest()->isAjaxRequest()) {
            $arCompany = \SB\Company::getCompanyData($arFields['ID']);
            $rsCompany = \CCrmCompany::GetList(
                $arOrder = array('ID' => 'DESC'),
                $arFilter = array(
                    '!ID' => $arFields['ID'],
                    '=TITLE' => trim($arCompany['TITLE']),
                    'CHECK_PERMISSIONS' => 'N',
                ),
                $arSelect = array()
            );
            if ($arCompanyDup = $rsCompany->fetch()) {
                $arCompanyDup = \CCrmCompany::GetById($arCompanyDup['ID'], false);
                $message = 'Компания с указанным названием "<a href="/crm/company/details/%s/" target="_blank">%s</a>" уже заведена в системе,<br/>ответственный - %s';
                $message = sprintf(
                    $message,
                    $arCompanyDup['ID'],
                    $arCompanyDup['TITLE'],
                    $arCompanyDup['ASSIGNED_BY_LAST_NAME'] . ' ' . $arCompanyDup['ASSIGNED_BY_NAME']
                );

                if (\CModule::IncludeModule('im')) {
                    $arMessageFields = array(
                        "TO_USER_ID" => $USER->GetID(),
                        "FROM_USER_ID" => 0,
                        "NOTIFY_TYPE" => IM_NOTIFY_SYSTEM,
                        "NOTIFY_MODULE" => "im",
                        "NOTIFY_TAG" => "",
                        "NOTIFY_EVENT" => "default",
                        "NOTIFY_MESSAGE" => $message,
                    );
                    \CIMNotify::Add($arMessageFields);
                }
            }
        }
    }

    public function OnAfterCrmLeadAdd(&$arFields)
    {
        global $USER;
        file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/upload/lead_add_log.txt', date('d.m.Y H:i:s') . ' - ' . $USER->GetID() . ' - ' . $_SERVER['REMOTE_ADDR'] . ' - ' . $_SERVER['REQUEST_URI'] . ' - ' . $_SERVER['HTTP_REFERER'] . PHP_EOL, FILE_APPEND);
        file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/upload/lead_add_log.txt', var_export($arFields, true) . PHP_EOL . PHP_EOL, FILE_APPEND);
        file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/upload/lead_add_log.txt', var_export(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), true) . PHP_EOL . PHP_EOL, FILE_APPEND);

        $resultUpdate = '';
        $arLead = \SB\Leads::getLeadData($arFields['ID']);
        if (!$arLead['CONTACT_ID'] && (!$arLead['COMPANY_ID'] || $arLead['COMPANY_ID'] == 0)) {
            if ($arLead['HAS_PHONE'] == 'Y') {
                $phoneLead = \SB\Phone::getPhoneLead($arLead['ID']);
                $arCompany = \SB\Company::findByCommunication('PHONE', $phoneLead);
                if ($arCompany[0]) {
                    $resultUpdate = \SB\Leads::updateLead($arLead['ID'], [
                        'COMPANY_ID' => $arCompany[0]['ID'],
                    ]);
                } else {
                    $arContact = \SB\Contacts::findByCommunication('PHONE', $phoneLead);
                    if ($arContact[0]) {
                        $fieldsToUpdate = [
                            'CONTACT_ID' => $arContact[0]['ID'],
                        ];
                        if ($arContact[0]['COMPANY_ID']) {
                            $fieldsToUpdate['COMPANY_ID'] = $arContact[0]['COMPANY_ID'];
                        }
                        $resultUpdate = \SB\Leads::updateLead($arLead['ID'], $fieldsToUpdate);
                    }
                }
            } elseif (!$resultUpdate && $arLead['HAS_EMAIL'] == 'Y') {
                $emailLead = \SB\Leads::getEmailLead($arLead['ID']);
                $arCompany = \SB\Company::findByCommunication('EMAIL', $emailLead);
                if ($arCompany[0]) {
                    $resultUpdate = \SB\Leads::updateLead($arLead['ID'], [
                        'COMPANY_ID' => $arCompany[0]['ID'],
                    ]);
                } else {
                    $arContact = \SB\Contacts::findByCommunication('EMAIL', $emailLead);
                    if ($arContact[0]) {
                        $fieldsToUpdate = [
                            'CONTACT_ID' => $arContact[0]['ID'],
                        ];
                        if ($arContact[0]['COMPANY_ID']) {
                            $fieldsToUpdate['COMPANY_ID'] = $arContact[0]['COMPANY_ID'];
                        }
                        $resultUpdate = \SB\Leads::updateLead($arLead['ID'], $fieldsToUpdate);
                    }
                }
            }
        }

        unset($arLead);
        $arLead = \SB\Leads::getLeadData($arFields['ID']);
        if ($arLead['COMPANY_ID']) {
            $arCompany = \SB\Company::getCompanyData(intval($arLead['COMPANY_ID']));
            if (\SB\Users::isUserFromSaleDepartment($arCompany['ASSIGNED_BY_ID'])) {
                $resultUpdate = \SB\Leads::updateLead($arLead['ID'], [
                    'UF_CRM_1680696222' => $arCompany['ASSIGNED_BY_ID'],
                ]);
            }
        } elseif ($arLead['CONTACT_ID']) {
            $arContact = \SB\Contacts::getContactData($arLead['CONTACT_ID']);
            if (\SB\Users::isUserFromSaleDepartment(intval($arContact['ASSIGNED_BY_ID']))) {
                $resultUpdate = \SB\Leads::updateLead($arLead['ID'], [
                    'UF_CRM_1680696222' => $arContact['ASSIGNED_BY_ID'],
                ]);
            }
        }
    }

    public function OnAfterCrmLeadUpdate(&$arFields)
    {
        global $USER;
        file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/upload/lead_update_log.txt', date('d.m.Y H:i:s') . ' - ' . $USER->GetID() . ' - ' . $_SERVER['REQUEST_URI'] . ' - ' . $_SERVER['HTTP_REFERER'] . PHP_EOL, FILE_APPEND);
        file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/upload/lead_update_log.txt', var_export($arFields, true) . PHP_EOL . PHP_EOL, FILE_APPEND);
        file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/upload/lead_update_log.txt', var_export(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), true) . PHP_EOL . PHP_EOL, FILE_APPEND);
    }

    public function onBeforeCrmLeadAdd(&$arFields)
    {
        global $APPLICATION, $USER;

        // если звонок не ресепшну, то запрещаем создавать лид
        if (
            $arFields['SOURCE_ID'] == 'CALL'
            && $arFields['ASSIGNED_BY_ID'] != 37
            && $arFields['ASSIGNED_BY_ID'] != 208
        ) {
            $message = 'Создание лидов по звонкам запрещено';
            $arFields['RESULT_MESSAGE'] = $message;
            $APPLICATION->ThrowException($message);
            return false;
        }

        // если письмо не ресепшну, то запрещаем создавать лид
        if (
            $arFields['SOURCE_ID'] == 'EMAIL'
            && (
                !$USER->GetID() || (
                    !\SB\Users::isDepartmentHead($USER->GetID())
                    && !$USER->IsAdmin()
                )
            )
            && \SB\Users::isUserFromSaleDepartment($arFields['ASSIGNED_BY_ID'])
        ) {
            $message = 'Создание лидов из почты менеджерам ОП запрещена';
            $arFields['RESULT_MESSAGE'] = $message;
            $APPLICATION->ThrowException($message);
            return false;
        }
    }

    public function onBeforeCrmDealAdd(&$arFields)
    {
        global $APPLICATION;
        if ($arFields['SOURCE_ID'] && !$arFields['LEAD_ID']) {
            $sourceName = \SB\Defines::getCrmStatusNameByStatusId('SOURCE', $arFields['SOURCE_ID']);
            if (
                strpos(mb_strtolower($sourceName), 'whatsapp') !== false
                && $arFields['ASSIGNED_BY_ID'] != 37
                && $arFields['ASSIGNED_BY_ID'] != 208
                && $arFields['ASSIGNED_BY_ID'] != 195
            ) {
                $message = 'Создание сделок напрямую из whatsapp запрещено. Необходимо создавать лид';
                $arFields['RESULT_MESSAGE'] = $message;
                $APPLICATION->ThrowException($message);
                return false;
            }
        }

        if (count(self::$dealError) > 0) {
            foreach (self::$dealError as $dealErrorData) {
                if ($dealErrorData['MSG']) {
                    $arFields['RESULT_MESSAGE'] = $dealErrorData['MSG'];
                    $APPLICATION->ThrowException($dealErrorData['MSG']);
                    return false;
                }
            }
        }
    }

    public function OnActivityAdd($ID, &$arFields)
    {
        // OWNER_TYPE_ID = 3 - контакт
        if ($arFields['PROVIDER_TYPE_ID'] === 'CALL') {
            $contact = [];
            if ($arFields['OWNER_TYPE_ID'] == 3) {
                $contact = \SB\Contacts::getContactData($arFields['OWNER_ID']);
            } else if ($arFields['OWNER_TYPE_ID'] == 2) {
                $deal = \SB\Deals::getDealData($arFields['OWNER_ID']);
                $contactId = $deal['CONTACT_ID'];
                if ($contactId > 0) {
                    $contact = \SB\Contacts::getContactData($contactId);
                }
            }
            $companyId = intval($contact['COMPANY_ID']);
            if ($companyId > 0) {
                $arBindings = \CCrmActivity::GetBindings($ID);

                // OWNER_TYPE_ID = 4 - компания
                $arBindings[] = array(
                    'OWNER_TYPE_ID' => 4,
                    'OWNER_ID' => $companyId
                );
                \CCrmActivity::SaveBindings($ID, $arBindings, false, false, false);
            }
        }
    }

    public static function addBindings(&$arFields)
    {
        global $DB;
        $arDeal = \SB\Deals::getDealData($arFields['ID']);
        \SB\Deals::$dealComentTexts = \SB\Deals::getDealCommentTexts($arFields['ID']);
        if ($arDeal['CATEGORY_ID'] == \SB\Defines::DEAL_SALE_CATEGORY_ID) {
            \SB\Deals::copyDealTimeline($arFields['UF_CRM_ID_DEAL_TELEMARKETING'], $arFields['ID']);
        }
        if ($arDeal['CATEGORY_ID'] == \SB\Defines::DEAL_TELEMARKETING_CATEGORY_ID) {
            if ($arDeal["COMPANY_ID"]) {
                \SB\Deals::copyDealCompanyTimeline($arDeal["COMPANY_ID"], $arFields['ID']);
            }

            $rsComIds = $DB->Query('SELECT * FROM b_crm_deal_contact WHERE DEAL_ID=' . intval($arFields['ID']));
            while ($arComId = $rsComIds->fetch()) {
                \SB\Deals::copyDealCotactTimeline(intval($arComId['CONTACT_ID']), $arFields['ID']);
            }
        }

        if ($arDeal[\SB\Defines::CRM_LEAD_DEAL_TAG_CODE]) {
            //Добавляем значения из лида в поле сделки
            $arUfTag = \SB\Deals::getIdUserFieldDeal($arDeal[\SB\Defines::CRM_LEAD_DEAL_TAG_CODE]);
            if (!empty($arUfTag)) {
                $fields = array(
                    "UF_TAG" => $arUfTag,
                );
                $oDeal = new \CCrmDeal(false);
                $oDeal->Update($arFields['ID'], $fields);
            }
        }
    }

    public static function autoDistributionDeal(&$arFields)
    {
        if ($arFields[\SB\Defines::CRM_LEAD_DEAL_TAG_CODE]) {
            //Сравниваем значения из Лида и Сделки
            \SB\Deals::compareFields(
                \SB\Deals::getLeadUserFieldValue($arFields[\SB\Defines::CRM_LEAD_DEAL_TAG_CODE])
            );
            $arResult = \SB\Deals::getDealUserFieldValue();
        }

        if ($arFields['LEAD_ID']) {
            if (
                !array_key_exists('CATEGORY_ID', $arFields)
                || $arFields['CATEGORY_ID'] == \SB\Defines::DEAL_SALE_CATEGORY_ID
            ) {
                $leadData = \SB\Leads::getLeadData($arFields['LEAD_ID']);
                /*Ответственный МОП*/
                if ($leadData['UF_CRM_1680696222']) {
                    $arFields['UF_CRM_RESPONSIBLE_MANAGER'] = intval($leadData['UF_CRM_1680696222']);
                } else {
                    $arFields['UF_CRM_RESPONSIBLE_MANAGER'] = \SB\SalesDepartment::getUserForAutoDistribution();
                    $arFields['UF_CRM_DATETIME_DISTRIBUTION'] = date('d.m.Y H:i:s');
                    $arFields['UF_AUTO_DISTRIBUTED'] = 1;
                }

                if (!$arFields['COMPANY_ID'] && !$arFields["COMPANY_BINDINGS"] && $leadData["COMPANY_ID"]) {
                    $arFields['COMPANY_ID'] = $leadData["COMPANY_ID"];
                } elseif (!$arFields['CONTACT_ID'] && !$arFields["CONTACT_BINDINGS"] && $leadData["CONTACT_ID"]) {
                    $arFields['CONTACT_ID'] = $leadData["CONTACT_ID"];
                }

                $observersIds = \Bitrix\Crm\Observer\ObserverManager::getEntityObserverIDs(\CCrmOwnerType::Lead, intval($arFields['LEAD_ID']));
                $observersIds[] = $arFields['UF_CRM_RESPONSIBLE_MANAGER'];
                $newRopId = \SB\Users::getUserDepartmentHeadId(intval($arFields['UF_CRM_RESPONSIBLE_MANAGER']));
                if ($newRopId) {
                    $observersIds[] = $newRopId;
                }
                $observersIds[] = 199;
                $observersIds = array_unique($observersIds);
                \Bitrix\Crm\Observer\ObserverManager::registerBulk($observersIds, \CCrmOwnerType::Lead, intval($arFields['LEAD_ID']));
            }
        } elseif ($arFields['UF_CRM_ID_DEAL_TELEMARKETING']) {
            $dealTelemarketData = \SB\Deals::getDealData(intval($arFields['UF_CRM_ID_DEAL_TELEMARKETING']));
            /*Ответственный МОП*/
            if ($dealTelemarketData['UF_CRM_642D664F3BB57']) {
                $arFields['UF_CRM_RESPONSIBLE_MANAGER'] = intval($dealTelemarketData['UF_CRM_642D664F3BB57']);
            } else {
                $arFields['UF_CRM_RESPONSIBLE_MANAGER'] = \SB\SalesDepartment::getUserForAutoDistribution();
                $arFields['UF_CRM_DATETIME_DISTRIBUTION'] = date('d.m.Y H:i:s');
                $arFields['UF_AUTO_DISTRIBUTED'] = 1;
            }
        }

        if ($arFields['UF_CRM_RESPONSIBLE_MANAGER']) {
            file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/upload/deal_ad_log.txt', date('d.m.Y H:i:s') . ' - ' . var_export($arFields, true) . PHP_EOL, FILE_APPEND);

            if ($arFields['COMPANY_ID']) {
                $arCompany = \SB\Company::getCompanyData($arFields['COMPANY_ID']);
                \SB\Company::delegate($arCompany['ID'], $arFields['UF_CRM_RESPONSIBLE_MANAGER'], $arCompany['ASSIGNED_BY_ID']);
            }
            if ($arFields['CONTACT_ID']) {
                $arContact = \SB\Contacts::getContactData($arFields['CONTACT_ID']);
                \SB\Contacts::delegate($arContact['ID'], $arFields['UF_CRM_RESPONSIBLE_MANAGER'], $arContact['ASSIGNED_BY_ID']);
            }
            if ($arFields["CONTACT_BINDINGS"] && is_array($arFields["CONTACT_BINDINGS"])) {
                foreach ($arFields["CONTACT_BINDINGS"] as $contact) {
                    $arContact = \SB\Contacts::getContactData($contact['CONTACT_ID']);
                    \SB\Contacts::delegate($arContact['ID'], $arFields['UF_CRM_RESPONSIBLE_MANAGER'], $arContact['ASSIGNED_BY_ID']);
                }
            }
            if ($arFields["COMPANY_BINDINGS"] && is_array($arFields["COMPANY_BINDINGS"])) {
                foreach ($arFields["COMPANY_BINDINGS"] as $company) {
                    $arCompany = \SB\Company::getCompanyData($company['COMPANY_ID']);
                    \SB\Company::delegate($arCompany['ID'], $arFields['UF_CRM_RESPONSIBLE_MANAGER'], $arCompany['ASSIGNED_BY_ID']);
                }
            }
            $arFields['ASSIGNED_BY_ID'] = $arFields['UF_CRM_RESPONSIBLE_MANAGER'];
        }
    }

    public static function getResponsibleManagerId($arFields)
    {
        if ($arFields['UF_AUTO_DISTRIBUTED']) {
            \SB\HLBlock\AutoDistributionDeals::add([
                'UF_DEAL_ID' => $arFields['ID'],
                'UF_MANAGER_ID' => $arFields['UF_CRM_RESPONSIBLE_MANAGER'],
                'UF_DATE_TIME' => date('d.m.Y H:i:s'),
                'UF_DEAL_CHECKED' => $arFields['UF_AUTO_DISTRIBUTED'],
                'UF_DATE' => date('d.m.Y'),
                'UF_MANAGER_CHECKED' => 0,
            ]);
            \SB\SalesDepartment::sendAlert($arFields['UF_CRM_RESPONSIBLE_MANAGER'], $arFields['ID'], $arFields['TITLE'], $arFields['LEAD_ID']);
        }
    }

    public static function fillContactCustomFields(&$arFields)
    {
        static $cache = [];

        $request = \Bitrix\Main\Application::getInstance()->getContext()->getRequest();

        $requestData = $request->getPostList()->toArray();

        if (!$requestData['CLIENT_DATA']) {
            return true;
        }

        $clientData = $requestData['CLIENT_DATA'];

//        \Bitrix\Main\Diag\Debug::writeToFile([
//            [
//                __FILE__,__LINE__,
//            ],
//            $clientData,
//        ], date('Y-m-d H:i:s'));

        if ($clientData && $clientData = json_decode($clientData, true)) {
            if ($clientData['CONTACT_DATA']) {
                foreach ($clientData['CONTACT_DATA'] as $key => $contactData) {
                    if ($contactData['HAS_CUSTOM_FIELDS'] != 'Y' || $contactData['id'] > 0) {
                        continue;
                    }
                    if ($cache[$key]) {
                        continue;
                    }

//                    \Bitrix\Main\Diag\Debug::writeToFile([
//                        [
//                            __FILE__,__LINE__,
//                        ],
//                        '$key' => $key,
//                        $contactData['FIELDS'],
//                    ], date('Y-m-d H:i:s'));

                    $cache[$key] = 'Y';
                    foreach ($contactData['FIELDS'] as $keyField => $valueField) {
                        $arFields[$keyField] = $valueField;
                    }

//                    \Bitrix\Main\Diag\Debug::writeToFile([
//                        [
//                            __FILE__,__LINE__,
//                        ],
//                        '$key' => $key,
//                        '$arFields' => $arFields,
//                    ], date('Y-m-d H:i:s'));

                    break;
                }
            }
        }

//        \Bitrix\Main\Diag\Debug::writeToFile([
//            [
//                __FILE__,__LINE__,
//            ],
//            $arFields['LAST_NAME'],
//            $arFields['NAME'],
//            $arFields['POST'],
//            $arFields['TYPE_ID'],
//            '$cache' => $cache,
//        ], date('Y-m-d H:i:s'));
//        die;

    }


    public static function setSaleType(&$deal)
    {
        $cDealFields = \SB\Deals::getDealData($deal["ID"]);

        if (
            $cDealFields["CATEGORY_ID"] == \SB\Defines::DEAL_SALE_CATEGORY_ID
            && $cDealFields["STAGE_SEMANTIC_ID"] != $deal["STAGE_SEMANTIC_ID"]
        ) {
            switch ($deal["STAGE_SEMANTIC_ID"]) {
                //проваленая сделка
                case "F":
                    if (!\SB\Deals::checkPrevSuccesDeals($deal["ID"])) {
                        $deal["UF_PREV_SALE"] = \SB\Defines::ufEnumIdbyXmlid(\SB\Defines::UF_PREV_SALE_ID, "PRIMARY_FAILED");
                    } else {
                        $deal["UF_PREV_SALE"] = \SB\Defines::ufEnumIdbyXmlid(\SB\Defines::UF_PREV_SALE_ID, "SECONDARY_FAILED");

                    }
                    break;
                //успешная сделка
                case "S":
                    if (!\SB\Deals::checkPrevSuccesDeals($deal["ID"])) {
                        $deal["UF_PREV_SALE"] = \SB\Defines::ufEnumIdbyXmlid(\SB\Defines::UF_PREV_SALE_ID, "PRIMARY_SUCCEED");
                    } else {
                        $deal["UF_PREV_SALE"] = \SB\Defines::ufEnumIdbyXmlid(\SB\Defines::UF_PREV_SALE_ID, "SECONDARY_SUCCEED");
                    }
                    break;
            }
        }
    }
}
