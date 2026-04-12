<?php

namespace SB;

use Bit\AmoCrm\Model\TimelineTable;
use Bitrix\Main\Numerator\Numerator;
use Bitrix\Crm\Timeline\Entity;

class Deals
{
    public static $dealComentTexts=[];
    /**
     * ВОзвращает массив данных по сделке
     * @param $dealId
     * @return array
     */
    public static function getDealData($dealId)
    {
        \CModule::IncludeModule('crm');

        $arDealData = \CCrmDeal::GetById($dealId, false);

        $dbres = \CCrmDeal::GetList(
            array('ID' => 'DESC'),
            array(
                'ID' => $dealId,
                'CHECK_PERMISSIONS' => 'N',
            )
        );
        if ($arDeal = $dbres->Fetch()) {
            // Получаем данные по контакту
            if ($arDealData) {
                $arDeal = array_merge($arDealData, $arDeal);
            }
            $arDeal['CONTACT'] = array();
            if ($arDeal['CONTACT_ID']) {
                $arDeal['CONTACT'] = Contacts::getContactData($arDeal['CONTACT_ID']);
            }
        }

        return $arDeal;
    }

    /**
     * ВОзвращает массыив со стадиями сделки
     * @param int $categoryId
     * @return array
     */
    public static function getStagesList($categoryId = 0)
    {
        \CModule::IncludeModule('crm');

        $stages = array();
        $allStages = \Bitrix\Crm\Category\DealCategory::getStageList($categoryId);
        foreach ($allStages as $stageID => $stageTitle) {
            $stages[$stageID] = $stageTitle;
        }
        return $stages;
    }

    /**
     * ВОзвращает массыив со стадиями сделки
     * @param int $categoryId
     * @return array
     */
    public static function getCloseStagesList($categoryId = 0)
    {
        \CModule::IncludeModule('crm');

        $stages = array();
        $allStages = \Bitrix\Crm\Category\DealCategory::getStageList($categoryId);
        $closeStagesStart = false;
        foreach ($allStages as $stageID => $stageTitle) {
            if (strpos($stageID, 'WON') !== false) {
                $closeStagesStart = true;
            }
            if ($closeStagesStart) {
                $stages[$stageID] = $stageTitle;
            }
        }

        return $stages;
    }

    /**
     * Делегирование сделки другому пользователю
     * @param $dealId
     * @param $toUser
     * @param $fromUser
     */
    public static function delegate($dealId, $toUser, $fromUser)
    {
        \Bitrix\Main\Loader::includeModule('crm');
        \Bitrix\Main\Loader::includeModule('tasks');

        $dealId = intval($dealId);
        $toUser = intval($toUser);
        $fromUser = intval(str_replace('user_', '', $fromUser));
        $arDeal = self::getDealData(intval($dealId));
        if ($arDeal) {
            if (!$fromUser) {
                return;
            }

            // меняем ответсвенного в сделке
            $deal = new \CCrmDeal(false);
            $fields = [];
            if ($arDeal['ASSIGNED_BY_ID'] == $fromUser) {
                $fields['ASSIGNED_BY_ID'] = $toUser;
            }
            if ($fields) {
                $deal->Update($dealId, $fields);
            }

            // переназначем задания БП
            $documentType = array(
                "crm",
                "CCrmDocumentDeal",
                "DEAL"
            );
            $documentId = array(
                "crm",
                "CCrmDocumentDeal",
                'DEAL_' . $dealId
            );
            $wflows = \CBPDocument::GetDocumentStates($documentType, $documentId);
            foreach ($wflows as $key => $value) {
                if ($value['STATE_NAME'] == 'InProgress') {
                    $dbTask = \CBPTaskService::GetList(
                        ["ID" => "DESC"],
                        ["WORKFLOW_ID" => $value['ID'], "USER_ID" => $fromUser, 'STATUS' => \CBPTaskStatus::Running],
                        false,
                        false,
                        [
                            "ID",
                            "WORKFLOW_ID",
                            "ACTIVITY",
                            "ACTIVITY_NAME",
                            "MODIFIED",
                            "OVERDUE_DATE",
                            "NAME",
                            "DESCRIPTION",
                            "PARAMETERS",
                            'IS_INLINE',
                            'STATUS',
                            'USER_STATUS',
                            'DOCUMENT_NAME',
                            'DELEGATION_TYPE'
                        ]
                    );
                    while ($arTask = $dbTask->GetNext()) {
                        $errors = [];
                        \CBPDocument::delegateTasks(
                            $fromUser,
                            $toUser,
                            $arTask['ID'],
                            $errors,
                            array(\CBPTaskDelegationType::AllEmployees)
                        );
                    }
                }
            }

            // меняем ответсвенного в задачах
            $rsTasks = \CTasks::GetList(
                ["ID" => "DESC"],
                [
                    "CHECK_PERMISSIONS" => 'N',
                    'UF_CRM_TASK' => ['D_' . $dealId],
                    "!REAL_STATUS" => 5,
                    "RESPONSIBLE_ID" => $fromUser,
                ]
            );
            while ($arTask = $rsTasks->fetch()) {
                if ($arDeal['UF_AUTO_DISTRIBUTED']) {
                    $obTask = new \CTasks(false);
                    $taskFields = ['RESPONSIBLE_ID' => $toUser];
                    if (strpos($arTask['TITLE'], 'Связаться с клиентом') !== false) {
                        if ($arDeal['LEAD_ID']) {
                            $taskFields['DEADLINE'] = date('d.m.Y H:i:s', time() + 600);
                        } else {
                            $taskFields['DEADLINE'] = date('d.m.Y H:i:s', time() + 3600);
                        }
                    }
                    $obTask->Update($arTask['ID'], $taskFields, array('USER_ID' => 1));
                } else {
                    \SB\Handler\Tasks::$autoClose = true;
                    $oTask = \CTaskItem::getInstance($arTask['ID'], 1);
                    try {
                        $oTask->complete();
                    } catch (TasksException $e) {

                    }
                    \SB\Handler\Tasks::$autoClose = false;
                }
            }

            // меняем постановщика в задачах
            $rsTasks = \CTasks::GetList(
                ["ID" => "DESC"],
                [
                    "CHECK_PERMISSIONS" => 'N',
                    'UF_CRM_TASK' => ['D_' . $dealId],
                    "!REAL_STATUS" => 5,
                    "CREATED_BY" => $fromUser,
                ]
            );
            while ($arTask = $rsTasks->fetch()) {
                $obTask = new \CTasks(false);
                $obTask->Update($arTask['ID'], ['CREATED_BY' => $toUser], array('USER_ID' => 1));
            }
        }
    }

    /**
     * Поиск первой успешно закрытой сделки у компании (и ее дочек) с постановкой задачи
     * @param $dealId
     */
    public static function addFirstSaleCompanyTask($dealId)
    {
        $arDeals = self::getDealData(intval($dealId));
        // если не из нужной воронки
        if ($arDeals['CATEGORY_ID'] != 0) {
            return false;
        }

        // если не в нужной стадии
        if ($arDeals['STAGE_ID'] != 'WON') {
            return false;
        }

        // закреплена ли компания в нашей сделке
        if (empty($arDeals['COMPANY_ID'])) {
            return false;
        }

        // получаем компанию закрепленная за нашей сделкой
        $arCompany = Company::getCompanyData($arDeals['COMPANY_ID']);

        // ищем родительскую компанию
        $rootCompanyId = $arDeals['COMPANY_ID'];
        if (!empty($arCompany['UF_PARENT_COMPANY'])) {
            $rootCompanyId = $arCompany['UF_PARENT_COMPANY'];
        }

        $arSubCompanies = Company::getSubCompaniesData($rootCompanyId);

        $allCompanyIDs[] = $rootCompanyId;
        foreach ($arSubCompanies as $arSubCompany) {
            $allCompanyIDs[] = $arSubCompany['ID'];
        }

        // находим нужные нам сделки по компаниям
        $arFindDeals = self::findDealsByCompanyIds($allCompanyIDs);

        // убираем из списка сделку, которую проверяем сейчас
        foreach ($arFindDeals as $key => $arFindDeal) {
            if (intval($dealId) == intval($arFindDeal['ID'])) {
                unset($arFindDeals[$key]);
                break;
            }
        }

        // если кроме текущей сделки есть еще сделки
        if (!empty($arFindDeals)) {
            return false;
        }

        // Иначе создаем задачу
        if (!\SB\Tasks::addFirstCompanySaleControlTask($dealId, $arDeals['TITLE'], $arCompany['TITLE'])) {
            return false;
        }

        return true;
    }

    /**
     * Находим все сделки для нужных компаний
     * @param $companyIds
     * @return array
     */
    public static function findDealsByCompanyIds($companyIds)
    {
        \CModule::IncludeModule('crm');

        $dbRes = \CCrmDeal::GetList(
            [
                'ID' => 'DESC',
            ],
            [
                'COMPANY_ID' => $companyIds,
                'CATEGORY_ID' => 0,
                '=STAGE_ID' => 'WON',
                'CHECK_PERMISSIONS' => 'N',
            ],
        );

        $arDeals = [];
        while ($arDeal = $dbRes->Fetch()) {
            $arDeals[] = $arDeal;
        }

        return $arDeals;
    }

    public static function copyDealTimeline($fromDealId, $toDealId)
    {
        global $DB, $USER_FIELD_MANAGER;

        if ($fromDealId && $toDealId) {
            $sql = 'SELECT b_crm_act.CREATED, b_crm_act.PROVIDER_TYPE_ID, b_crm_act.ID, b_crm_act.SUBJECT FROM b_crm_act_bind LEFT JOIN b_crm_act ON b_crm_act.ID=b_crm_act_bind.ACTIVITY_ID WHERE b_crm_act_bind.OWNER_TYPE_ID=2 AND b_crm_act_bind.OWNER_ID=' . $fromDealId;
            $rsEvent = $DB->Query($sql);
            while ($arEvent = $rsEvent->fetch()) {
                $arBindings = \CCrmActivity::GetBindings($arEvent['ID']);
                $arBindings[] = array(
                    'OWNER_TYPE_ID' => 2,
                    'OWNER_ID' => $toDealId
                );
                \CCrmActivity::SaveBindings($arEvent['ID'], $arBindings, false, false, false);
            }

            \Bitrix\Main\Loader::includeModule('crm');
            $comments = self::getComments($fromDealId);
            self::appendComments($comments, $toDealId);
        }
    }

    public static function copyDealCompanyTimeline($fromCompanyId, $toDealId)
    {
        global $DB;
        if ($fromCompanyId && $toDealId) {
            \Bitrix\Main\Loader::includeModule('crm');
            $userIds = \SB\Users::getDepartmenUserIds(Defines::TELEMARKETING_SALE_DEPARTMENT_ID);
            $userIds[] = Defines::ANASTASIA_GNUTOVA_USER_ID;
            $userIds[] = Defines::ADMIN_USER_ID;

            $userIdsSQL = implode(",", $userIds);
            $date = date('Y-m-d', strtotime('-3 days'));
            $sql = 'SELECT b_crm_act.CREATED, b_crm_act.PROVIDER_TYPE_ID, b_crm_act.ID, b_crm_act.SUBJECT FROM b_crm_act_bind LEFT JOIN b_crm_act ON b_crm_act.ID=b_crm_act_bind.ACTIVITY_ID WHERE b_crm_act_bind.OWNER_TYPE_ID=' . \CCrmOwnerType::Company . ' AND b_crm_act_bind.OWNER_ID=' . $fromCompanyId . ' and b_crm_act.AUTHOR_ID in (' . $userIdsSQL . ') and cast(b_crm_act.LAST_UPDATED as Date)>' . '"' . $date . '"';
            $rsEvent = $DB->Query($sql);
            while ($arEvent = $rsEvent->fetch()) {
                $arBindings = \CCrmActivity::GetBindings($arEvent['ID']);
                $arBindings[] = array(
                    'OWNER_TYPE_ID' => \CCrmOwnerType::Deal,
                    'OWNER_ID' => $toDealId
                );
                \CCrmActivity::SaveBindings($arEvent['ID'], $arBindings, false, false, false);
            }
            $comments = self::getComments($fromCompanyId, \CCrmOwnerType::Company);
            self::appendComments($comments, $toDealId, $date, $userIds);
        }
    }

    public static function getComments($id, $entityType = \CCrmOwnerType::Deal)
    {
        $result = \Bitrix\Crm\Timeline\Entity\TimelineTable::getList(
            [
                'order' => ['CREATED' => 'ASC'],
                'filter' => [
                    'TYPE_ID' => \Bitrix\Crm\Timeline\TimelineType::COMMENT,
                    'BINDINGS.ENTITY_ID' => $id,
                    'BINDINGS.ENTITY_TYPE_ID' => $entityType
                ],
            ]
        );
        return $result->fetchAll();
    }

    public static function appendComments($comments, $toDealId, $fromDateTime = false, $userIds = [])
    {
        global $DB, $USER_FIELD_MANAGER;

        foreach ($comments as $comment) {
            if ($userIds && !in_array($comment["AUTHOR_ID"], $userIds)||in_array(preg_replace('/\W/mu',"",$comment["COMMENT"]),self::$dealComentTexts)) {
                continue;
            }
            if ($fromDateTime && strtotime($comment["CREATED"]) < strtotime($fromDateTime)) {
                continue;
            }

            self::$dealComentTexts[]=preg_replace('/\W/mu',"",$comment["COMMENT"]);
            $arrComment = [
                'TEXT' => $comment["COMMENT"],
                'SETTINGS' => $comment["SETTINGS"],
                'AUTHOR_ID' => $comment["AUTHOR_ID"],
                'BINDINGS' => [['ENTITY_TYPE_ID' => \CCrmOwnerType::Deal, 'ENTITY_ID' => $toDealId]]
            ];
            $commentId = \Bitrix\Crm\Timeline\CommentEntry::create($arrComment);

            $files = [];
            if ($comment["SETTINGS"]["HAS_FILES"] == 'Y') {
                $ufFiles = $USER_FIELD_MANAGER->GetUserFields(\Bitrix\Crm\Timeline\CommentController::UF_FIELD_NAME, $comment['ID']);
                if ($ufFiles["UF_CRM_COMMENT_FILES"]["VALUE"] && is_array($ufFiles["UF_CRM_COMMENT_FILES"]["VALUE"])) {
                    foreach ($ufFiles["UF_CRM_COMMENT_FILES"]["VALUE"] as $diskAttachedFileId) {
                        $rsDiskFile = $DB->Query('SELECT * FROM b_disk_attached_object WHERE ID=' . intval($diskAttachedFileId));
                        if ($arDiskFile = $rsDiskFile->Fetch()) {
                            $files[] = 'n' . $arDiskFile['OBJECT_ID'];
                        }
                    }
                    if ($files) {
                        \Bitrix\Crm\Timeline\CommentEntry::update($commentId, [
                            'FILES' => $files,
                            'SETTINGS' => ['HAS_FILES' => 'Y'],
                        ]);
                    }
                }
            }
        }
    }

    public static function getDealCommentTexts($dealId){
        $comments = self::getComments($dealId);
        $commentText=[];
        foreach ($comments as $comment){
            $commentText[]=preg_replace('/\W/mu',"",$comment["COMMENT"]);
        }
        return $commentText;
    }



    public static function copyDealCotactTimeline($contactId, $toDealId)
    {
        global $DB;
        $userIds = \SB\Users::getDepartmenUserIds(Defines::TELEMARKETING_SALE_DEPARTMENT_ID);
        $userIds[] = Defines::ANASTASIA_GNUTOVA_USER_ID;
        $userIds[] = Defines::ADMIN_USER_ID;
        $userIdsSQL = implode(",", $userIds);

        $date = date('Y-m-d', strtotime('-3 days'));
        $sql = 'SELECT b_crm_act.CREATED, b_crm_act.PROVIDER_TYPE_ID, b_crm_act.ID, b_crm_act.SUBJECT FROM b_crm_act_bind LEFT JOIN b_crm_act ON b_crm_act.ID=b_crm_act_bind.ACTIVITY_ID WHERE b_crm_act_bind.OWNER_TYPE_ID=' . \CCrmOwnerType::Contact . ' AND b_crm_act_bind.OWNER_ID=' . $contactId . ' and b_crm_act.AUTHOR_ID in (' . $userIdsSQL . ') and cast(b_crm_act.LAST_UPDATED as Date)>' . '"' . $date . '"';
        $rsEvent = $DB->Query($sql);
        while ($arEvent = $rsEvent->fetch()) {
            $arBindings = \CCrmActivity::GetBindings($arEvent['ID']);
            $arBindings[] = array(
                'OWNER_TYPE_ID' => \CCrmOwnerType::Deal,
                'OWNER_ID' => $toDealId
            );
            \CCrmActivity::SaveBindings($arEvent['ID'], $arBindings, false, false, false);
        }
        $comments = self::getComments($contactId, \CCrmOwnerType::Contact);
        self::appendComments($comments, $toDealId, $date, $userIds);
    }


    public static function checkPrevSuccesDeals($dealId)
    {
        $arDeals = self::getDealData(intval($dealId));
        // закреплена ли компания в нашей сделке
        if (empty($arDeals['COMPANY_ID'])) {
            return false;
        }
        // получаем компанию закрепленная за нашей сделкой
        $arCompany = Company::getCompanyData($arDeals['COMPANY_ID']);
        // ищем родительскую компанию
        $rootCompanyId = $arDeals['COMPANY_ID'];
        if (!empty($arCompany['UF_PARENT_COMPANY'])) {
            $rootCompanyId = $arCompany['UF_PARENT_COMPANY'];
        }
        $arSubCompanies = Company::getSubCompaniesData($rootCompanyId);
        $allCompanyIDs[] = $rootCompanyId;
        foreach ($arSubCompanies as $arSubCompany) {
            $allCompanyIDs[] = $arSubCompany['ID'];
        }
        // находим нужные нам сделки по компаниям
        $arFindDeals = self::findDealsByCompanyIds($allCompanyIDs);
        // перебираем сделки исключая текущую до первой удачно закрытой
        foreach ($arFindDeals as $key => $arFindDeal) {
            if (
                intval($dealId) != intval($arFindDeal['ID'])&&
                $arFindDeal['STAGE_ID'] == 'WON'//на случай рефакторинга функции findDealsByCompanyIds
               ) {
                return true;
            }
        }
        return false;
    }

    public static function findClosedByCompanyIds($companyIds)
    {
        \CModule::IncludeModule('crm');

        $oDeals = \CCrmDeal::GetList(
            [
                'MOVED_TIME' => 'DESC',
            ],
            [
                'COMPANY_ID' => $companyIds,
                "CATEGORY_ID"=>\SB\Defines::DEAL_SALE_CATEGORY_ID,
                "CLOSED"=>"Y",
                'CHECK_PERMISSIONS' => 'N',
            ],
        );

        $arDeals = [];
        while($deal=$oDeals->fetch()){
            $arDeals[]=$deal;
        }
        return $arDeals;
    }


    public static function findClosedByCompanyIds_SQL($companyIds)
    {
        global $DB;

       $sql = 'SELECT b_crm_deal.ID ,b_crm_deal.MOVED_TIME,b_crm_deal.STAGE_SEMANTIC_ID FROM b_crm_deal WHERE b_crm_deal.COMPANY_ID in (' . implode(",",$companyIds) . ') AND b_crm_deal.CATEGORY_ID='.\SB\Defines::DEAL_SALE_CATEGORY_ID.' and b_crm_deal.CLOSED="Y" ORDER BY MOVED_TIME';

        $oDeals = $DB->Query($sql);

        $arDeals = [];
        while($deal=$oDeals->fetch()){
            $arDeals[]=$deal;
        }
        return $arDeals;
    }

    public static function compareFields($arUserFieldsLead)
    {
        $arResul = [];
        //Получаем значения пользовательского поля UF_TAG сделки
        $arTagDeal = self::getDealUserFieldValue();

        //Проверяем есть ли значение поля из лида в поле сделки, если нет то добавляем его
        if (is_array($arUserFieldsLead)) {
            foreach ($arUserFieldsLead as $value => $xmlId) {
                if (!array_key_exists($value, $arTagDeal)) {
                    $enumData = [
                        'VALUE' => $value,
                        'DEF' => 'N',
                        'SORT' => 4000,
                        'XML_ID' => $xmlId,
                    ];
                    $obEnum = new \CUserFieldEnum;
                    $obEnum->SetEnumValues(\SB\Defines::CRM_DEAL_UF_TAG_ID, [
                        "n0" => $enumData,
                    ]);
                }
            }
        }
    }

    public static function getIdUserFieldDeal($arID)
    {
        //Получаем массив ID значений для записи в поле сделки
        $arUserFieldsLead = self::getLeadUserFieldValue($arID);
        $arTagDeal = self::getDealUserFieldValue();
        if (is_array($arUserFieldsLead)) {
            foreach ($arUserFieldsLead as $value => $xmlId) {
                if (array_key_exists($value, $arTagDeal)) {
                    $arResul[] = $arTagDeal[$value];
                }
            }

            return $arResul ?: [];
        }
        return false;
    }

    public static function getDealUserFieldValue()
    {
        //Получаем все значения из поля UF_TAG сделки и формируем массив
        $ufTagDeal = \SB\Defines::getUfListValue('UF_TAG', \SB\Defines::CRM_DEAL_UF_TAG_ID);
        foreach ($ufTagDeal as $tagDeal) {
            $arTagDeal[trim($tagDeal['VALUE'])] = $tagDeal['ID'];
        }
        return $arTagDeal;
    }

    public static function getLeadUserFieldValue($arIDs)
    {
        //Получаем значения поля по ID и формируем массив
        if (is_array($arIDs)){
            foreach ($arIDs as $ID){
                $UserField = \CUserFieldEnum::GetList(array(), array("ID" => intval($ID)));
                if($UserFieldAr = $UserField->GetNext()){
                    $UserFields[trim($UserFieldAr["VALUE"])] = $UserFieldAr["XML_ID"];
                }
            }
            return $UserFields;
        }
        return false;
    }
}