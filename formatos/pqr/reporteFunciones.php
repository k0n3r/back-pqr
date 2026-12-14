<?php

use App\Bundles\pqr\formatos\pqr\FtPqr;
use App\Bundles\pqr\helpers\UtilitiesPqr;
use App\Bundles\pqr\Services\FtPqrService;
use App\Bundles\pqr\Entity\PqrForm as PqrFormEntity;
use App\Bundles\pqr\Entity\PqrFormField as PqrFormFieldEntity;
use App\Service\LegacyServiceLocator;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Saia\controllers\DateController;
use Saia\models\busqueda\BusquedaComponente;
use Saia\models\busqueda\BusquedaFiltroTemp;
use Saia\models\Dependencia;
use Saia\models\formatos\CampoSeleccionados;
use Saia\models\tarea\TareaEstado;
use Saia\models\vistas\VfuncionarioDc;

include_once dirname(__DIR__).'/reporteFuncionesGenerales.php';
$fileAdditionalFunctions = __DIR__.'/functionsReport.php';
if (file_exists($fileAdditionalFunctions)) {
    include_once $fileAdditionalFunctions;
}

$fileAdditionalFunctions = LegacyServiceLocator::getInstance()->projectDir.'/src/Bundles/client/pqr/functionsReportPqr.php';
if (file_exists($fileAdditionalFunctions)) {
    include_once $fileAdditionalFunctions;
}

/**
 * Precarga en batch los Documento de la página (ver preloadDocuments() en
 * reportLibraries/reportPreload.php) para que totalTask()/getResponsible()
 * los reutilicen en vez de instanciar uno nuevo por fila.
 *
 * Guardada con function_exists(): dos reportes con ruta_libreria distinta
 * pueden resolverse en el mismo proceso PHP (mismo request batch, un test,
 * un worker) y esta función es global — sin el guard, el segundo reporte
 * que la declare produce un fatal "Cannot redeclare function".
 *
 * @param array<int, array<string, mixed>> $rows
 * @author Andres Agudelo <andres.agudelo@saiasoftware.com> 2026-09-15
 */
if (!function_exists('preloadReportRows')) {
    function preloadReportRows(array $rows): void
    {
        preloadDocuments(array_column($rows, 'iddocumento'));
    }
}

/**
 * @param int $idft
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function setFtPqr(int $idft): void
{
    $GLOBALS['FtPqr'] = UtilitiesPqr::getInstanceForFtId($idft);
}

/**
 * @return FtPqr
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function getFtPqr(): FtPqr
{
    return $GLOBALS['FtPqr'];
}

/**
 * @param int $idft
 * @param     $numero
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function viewFtPqr(int $idft, $numero): string
{
    setFtPqr($idft);
    $FtPqr = getFtPqr();

    return view((int)$FtPqr->documento_iddocumento, $numero);
}

/**
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function getExpiration(): string
{
    $FtPqr = getFtPqr();

    return $FtPqr->getService()->getColorExpiration();
}

/**
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function getEndDate(): string
{
    $FtPqr = getFtPqr();

    return $FtPqr->getService()->getEndDate();
}

/**
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function getDaysLate(): string
{
    $FtPqr = getFtPqr();

    return $FtPqr->getService()->getDaysLate();
}

/**
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function getDaysWait(): string
{
    $FtPqr = getFtPqr();

    return $FtPqr->getService()->getDaysWait();
}

/**
 * @param int $iddocumento
 * @param     $fkCampoOpciones
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function getValueSysTipo(int $iddocumento, $fkCampoOpciones): string
{
    if ($fkCampoOpciones == PqrFormFieldEntity::FIELD_NAME_SYS_TIPO) {
        return 'Sin Tipo';
    }

    $tipo = '';
    if ($valor = CampoSeleccionados::findColumn('valor', [
        'fk_campo_opciones' => $fkCampoOpciones,
        'fk_documento'      => $iddocumento,
    ])) {
        $tipo = $valor[0];
    }

    return $tipo;
}

/**
 * @param int $iddocumento
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function totalTask(int $iddocumento): string
{
    $data = UtilitiesPqr::getFinishTotalTask(getDocument($iddocumento));

    return "{$data['finish']}/{$data['total']}";
}

/**
 * @param int $idft
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function totalAnswers(int $idft): string
{
    global $idbusquedaComponenteRespuesta;

    $FtPqr = getFtPqr();

    if (!$idbusquedaComponenteRespuesta) {
        $GLOBALS['idbusquedaComponenteRespuesta'] = BusquedaComponente::findColumn('idbusqueda_componente', [
            'nombre' => 'respuesta_pqr',
        ])[0];
    }

    $records = $FtPqr->getService()->getPqrAnswers();
    $cant = count($records);
    if (!$cant) {
        return 0;
    }

    $url = 'views/buzones/grilla.php?';
    $url .= http_build_query([
        'variable_busqueda'     => json_encode(['idft_pqr' => $idft]),
        'idbusqueda_componente' => $idbusquedaComponenteRespuesta,
    ]);

    $numero = $FtPqr->getDocument()->numero;
    $answers = [];
    foreach ($records as $FtPqrRespuesta) {
        $fecha = DateController::convertDate($FtPqrRespuesta->getDocument()->fecha, DateController::PUBLIC_DATE_FORMAT);
        $answers[] = "<a class='kenlace_saia' data-enlace='$url' title='Respuestas a PQR No $numero' href='#'>{$FtPqrRespuesta->getDocument()->numero} - $fecha</a>";
    }
    $separator = reportParam('tempUrl') !== null ? '|' : '<br/>';

    return implode($separator, $answers);
}

/**
 * @param int $iddocumento
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function getResponsible(int $iddocumento): string
{
    $tareas = getDocument($iddocumento)->getService()->getTasks();
    if (!$tareas) {
        return '';
    }

    $responsible = [];
    foreach ($tareas as $Tarea) {
        if ($Tarea->getService()->getState()->valor == TareaEstado::CANCELADA) {
            continue;
        }

        $funcionarios = $Tarea->getService()->getManagers();
        foreach ($funcionarios as $Funcionario) {
            $responsible[$Funcionario->getPK()] = $Funcionario->getName();
        }
    }
    $separator = reportParam('tempUrl') !== null ? '|' : '<br/>';

    return implode($separator, $responsible);
}

/**
 * Obtiene la experiencia en gestion de la ultima
 * calificacion realizada
 *
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-11-10
 */
function qualificationGest(): string
{
    $FtPqr = getFtPqr();
    $FtPqrCalificacion = $FtPqr->getLastCalificacion();

    return $FtPqrCalificacion ? $FtPqrCalificacion->getFieldValue('experiencia_gestion') : '-';
}

/**
 * Obtiene la experiencia en servicio de la ultima
 * calificacion realizada
 *
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-11-10
 */
function qualificationServ(): string
{
    $FtPqr = getFtPqr();
    $FtPqrCalificacion = $FtPqr->getLastCalificacion();

    return $FtPqrCalificacion ? $FtPqrCalificacion->getFieldValue('experiencia_servicio') : '-';
}

/**
 * @param int $iddocumento
 * @param string $estado
 * @param int $idft
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function options(int $iddocumento, string $estado, int $idft): string
{
    if (reportParam('exportColumns')) {
        return "-";
    }

    $options = match ($estado) {
        FtPqr::ESTADO_PROCESO => <<<HTML
             <a href="#" class="dropdown-item addTask" data-id="$iddocumento" data-idft="$idft">
                 <i class="fa fa-plus"></i> <span data-i18n="pqr.asignar_tarea">Asignar tarea</span>
             </a>
             <a href="#" class="dropdown-item viewTask" data-id="$iddocumento" data-idft="$idft">
                <i class="fa fa-eye"></i> <span data-i18n="g.tareas">Tareas</span>
            </a>
            <a href="#" class="dropdown-item edit" data-id="$iddocumento" data-idft="$idft">
                 <i class="fa fa-edit"></i> <span data-i18n="pqr.validar_pqr">Validar PQRSF</span>
             </a>
            <a href="#" class="dropdown-item editUser" data-id="$iddocumento" data-idft="$idft">
                 <i class="fa fa-user"></i> <span data-i18n="pqr.datos_remitente">Datos remitente</span>
             </a>
             <a href="#" class="dropdown-item history" data-id="$iddocumento" data-idft="$idft">
                 <i class="fa fa-history"></i> <span data-i18n="pqr.historial">Historial</span>
             </a>
             <a href="#" class="dropdown-item answer" data-id="$iddocumento" data-idft="$idft">
                <i class="fa fa-mail-reply"></i> <span data-i18n="pqr.responder">Responder</span>
            </a>
            HTML,
        FtPqr::ESTADO_TERMINADO => <<<HTML
             <a href="#" class="dropdown-item addTask" data-id="$iddocumento" data-idft="$idft">
                 <i class="fa fa-plus"></i> <span data-i18n="pqr.asignar_tarea">Asignar tarea</span>
             </a>
             <a href="#" class="dropdown-item viewTask" data-id="$iddocumento" data-idft="$idft">
                <i class="fa fa-eye"></i> <span data-i18n="g.tareas">Tareas</span>
            </a>
             <a href="#" class="dropdown-item history" data-id="$iddocumento" data-idft="$idft">
                 <i class="fa fa-history"></i> <span data-i18n="pqr.historial">Historial</span>
             </a>
             <a href="#" class="dropdown-item answer" data-id="$iddocumento" data-idft="$idft">
                <i class="fa fa-mail-reply"></i> <span data-i18n="pqr.responder">Responder</span>
            </a>
            HTML,
        default => <<<HTML
             <a href="#" class="dropdown-item addTask" data-id="$iddocumento" data-idft="$idft">
                 <i class="fa fa-plus"></i> <span data-i18n="pqr.asignar_tarea">Asignar tarea</span>
             </a>
            <a href="#" class="dropdown-item edit" data-id="$iddocumento" data-idft="$idft">
                 <i class="fa fa-edit"></i> <span data-i18n="pqr.validar_pqr">Validar PQRSF</span>
             </a>
            <a href="#" class="dropdown-item editUser" data-id="$iddocumento" data-idft="$idft">
                 <i class="fa fa-user"></i> <span data-i18n="pqr.datos_remitente">Datos remitente</span>
             </a>
             <a href="#" class="dropdown-item history" data-id="$iddocumento" data-idft="$idft">
                 <i class="fa fa-history"></i> <span data-i18n="pqr.historial">Historial</span>
             </a>
             <a href="#" class="dropdown-item answer" data-id="$iddocumento" data-idft="$idft">
                <i class="fa fa-mail-reply"></i> <span data-i18n="pqr.responder">Responder</span>
            </a>
             <a href="#" class="dropdown-item finish" data-id="$iddocumento" data-idft="$idft">
                 <i class="fa fa-check"></i> <span data-i18n="pqr.terminar">Terminar</span>
             </a>
             <a href="#" class="dropdown-item cancel" data-id="$iddocumento" data-idft="$idft">
                 <i class="fa fa-exclamation-triangle"></i> <span data-i18n="pqr.anular">Anular</span>
             </a>
            HTML,
    };

    return <<<HTML
        <div class="dropdown">
            <button class="btn bg-institutional mx-1" type="button" data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                <i class="fa fa-ellipsis-v"></i>
            </button>
            <div class="dropdown-menu dropdown-menu-left bg-white" role="menu">
               $options
            </div>
        </div>
        HTML;
}

/**
 * @param int $dependenciaId
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function setDependencia(int $dependenciaId): void
{
    $GLOBALS['Dependencia'] = new Dependencia($dependenciaId);
}

/**
 * @return Dependencia
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function getDependencia(): Dependencia
{
    return $GLOBALS['Dependencia'];
}

/**
 * @param int $dependenciaId
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function getNombreDependencia(int $dependenciaId): string
{
    setDependencia($dependenciaId);
    $Dependencia = getDependencia();

    return (string)($Dependencia->nombre ?? '');
}

/**
 * @return QueryBuilder
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function QbDependencia(): QueryBuilder
{
    $Dependencia = getDependencia();

    $serviceLocator = LegacyServiceLocator::getInstance();

    return $serviceLocator
        ->getConnection()->createQueryBuilder()
        ->select('count(sys_dependencia) as cant')
        ->from('vpqr', 'v')
        ->where('sys_dependencia = :dependencyId')
        ->setParameter('dependencyId', $Dependencia->getPK(), ParameterType::INTEGER);
}

function filterByFiltroTemp(): string
{
    if (isset($GLOBALS['whereFiltroTemp'])) {
        return $GLOBALS['whereFiltroTemp'];
    }

    $where = '';
    $idBusquedaFiltroTemp = (int)reportParam('idbusqueda_filtro_temp');
    if ($idBusquedaFiltroTemp) {
        $BusquedaFiltroTemp = new BusquedaFiltroTemp($idBusquedaFiltroTemp);
        $where = $BusquedaFiltroTemp->detalle;
    }

    return $GLOBALS['whereFiltroTemp'] = $where;
}


/**
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function getCantidad(): string
{
    $Qb = QbDependencia();
    if ($where = filterByFiltroTemp()) {
        $Qb->andWhere($where);
    }
    $cant = $Qb->executeQuery()->fetchOne();

    return createView(PqrFormEntity::FILTER_TODOS, (int)$cant);
}

/**
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function getPendientes(): string
{
    $Qb = QbDependencia()
        ->andWhere('sys_estado IN (:estado)')
        ->setParameter('estado', [FtPqr::ESTADO_PROCESO, FtPqr::ESTADO_PENDIENTE], ArrayParameterType::STRING);

    if ($where = filterByFiltroTemp()) {
        $Qb->andWhere($where);
    }

    $cant = $Qb->executeQuery()->fetchOne();

    return createView(PqrFormEntity::FILTER_PENDIENTES, (int)$cant);
}

/**
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function getResueltas(): string
{
    $Qb = QbDependencia()
        ->andWhere('sys_estado LIKE :estado')
        ->setParameter('estado', FtPqr::ESTADO_TERMINADO);

    if ($where = filterByFiltroTemp()) {
        $Qb->andWhere($where);
    }
    $cant = $Qb->executeQuery()->fetchOne();

    return createView(PqrFormEntity::FILTER_RESUELTAS, (int)$cant);
}

/**
 * @return int
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function getComponenteRepTodos(): int
{
    if (!$GLOBALS['idbusquedaComponenteRepTodos']) {
        $GLOBALS['idbusquedaComponenteRepTodos'] = BusquedaComponente::findColumn('idbusqueda_componente', [
            'nombre' => PqrFormEntity::NOMBRE_REPORTE_TODOS,
        ])[0];
    }

    return (int)$GLOBALS['idbusquedaComponenteRepTodos'];
}

/**
 * @param string $filterName
 * @param int $cant
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function createView(string $filterName, int $cant): string
{
    if (reportParam('exportColumns')) {
        return $cant;
    }

    $Dependencia = getDependencia();
    $url = 'views/buzones/grilla.php?';

    $url .= http_build_query([
        'idbusqueda_filtro_temp' => (int)reportParam('idbusqueda_filtro_temp'),
        'idbusqueda_componente'  => getComponenteRepTodos(),
        'variable_busqueda'      => json_encode([
            'sys_dependencia' => $Dependencia->getPK(),
            'filterName'      => $filterName,
        ]),
    ]);

    return <<<HTML
        <a class='kenlace_saia' data-enlace='$url' title='PQRS' href='#'>
                <button class='btn btn-complete'>$cant</button>
        </a>
        HTML;
}

/**
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-04-12
 */
function filter_pqr(): string
{
    $response = "1=1";
    $variableBusqueda = reportParam('variable_busqueda');
    if (!$variableBusqueda) {
        return $response;
    }

    $params = json_decode((string)$variableBusqueda, true);
    if (!isset($params['sys_dependencia']) || !is_numeric($params['sys_dependencia'])) {
        return $response;
    }
    $sysDependencia = (int)$params['sys_dependencia'];

    return match ($params['filterName']) {
        PqrFormEntity::FILTER_PENDIENTES => "sys_dependencia=$sysDependencia AND sys_estado IN ('".FtPqr::ESTADO_PENDIENTE."','".FtPqr::ESTADO_PROCESO."')",
        PqrFormEntity::FILTER_RESUELTAS => "sys_dependencia=$sysDependencia AND sys_estado LIKE '".FtPqr::ESTADO_TERMINADO."'",
        default => "sys_dependencia=$sysDependencia",
    };
}

/**
 * Si esta activo, filtra de la siguiente manera:
 * 1. El funcionario logado si tiene la funcion "FUNCTION_ADMIN_PQR" podra ver todas las pqr
 * 2. El funcionario logado si tiene la funcion "FUNCTION_ADMIN_DEP_PQR" podra ver todas las pqr que pertenezca
 * a la dependencia a las cuales tiene asignada bajo el rol como las dependencias hijas de dichos roles
 * 3. Si no tiene ninguna funcion vinculada solo padre ver las pqr a las cuales se le hayan asignado
 * por tarea
 *
 * @param string $nameReport
 * @return string
 * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-07-01
 */
function filter_pqr_admin(string $nameReport): string
{
    $nameReport = strtoupper($nameReport);

    $em = LegacyServiceLocator::getInstance()->getEntityManager();
    $PqrForm = $em->getRepository(PqrFormEntity::class)->findActiveOrFail();
    $PqrFormField = $em->getRepository(PqrFormFieldEntity::class)->findByName('sys_dependencia');

    if (!$PqrFormField || !$PqrForm->isEnableFilterDep()) {
        return '';
    }

    $Funcionario = LegacyServiceLocator::getInstance()->getSecurity()->getUser()?->getUserLegacy();

    if (!$Funcionario) {
        return ' AND 1=0';
    }

    $isAdmin = $Funcionario->getService()->hasFunction(FtPqrService::FUNCTION_ADMIN_PQR);
    if ($isAdmin) {
        return '';
    }

    $subconsulta = "SELECT DISTINCT iddocumento FROM vpqr v JOIN tarea t ON v.iddocumento = t.relacion_id JOIN tarea_funcionario tf on tf.fk_tarea=t.idtarea WHERE v.sys_estado='$nameReport' AND t.relacion=1 AND tf.tipo=1 AND tf.estado=1 AND tf.externo=0 AND tf.usuario = {$Funcionario->getPK()}";

    $isAdminDep = $Funcionario->getService()->hasFunction(FtPqrService::FUNCTION_ADMIN_DEP_PQR);
    if (!$isAdminDep) {
        return " AND v.iddocumento IN ($subconsulta)";
    }

    $records = VfuncionarioDc::getBasicQb()
        ->select('iddependencia')
        ->distinct()
        ->andWhere('idfuncionario =:idfuncionario')
        ->setParameter('idfuncionario', $Funcionario->getPK(), ParameterType::INTEGER)
        ->executeQuery()->fetchAllAssociative();

    if (!$records) {
        return '1=0';
    }

    $ids = [];
    foreach ($records as $id) {
        $ids[] = $id['iddependencia'];
        $children = (new Dependencia($id['iddependencia']))->getChildren();
        foreach ($children as $DependenciaChild) {
            $ids[] = $DependenciaChild->getPK();
        }
    }

    return " AND (sys_dependencia IN (".implode(',', array_unique($ids)).") OR v.iddocumento IN ($subconsulta))";
}
