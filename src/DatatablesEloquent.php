<?php
/**************************************************************************
 * @author Pierluigi Fazzini <fazzinipielruigi@gmail.com>
 * License           : MIT
 * File Name         : DatatablesEloquent.php
 * Description       : Manage filter, sorting and response for the ColumnControl plugin of datatables.net
 *
 * Revision History  :
 * Date				Author    		        Comments
 * -----------------------------------------------------------------------------------
 * 01/02/2026		Pierluigi Fazzini		Created.
 *
* /*************************************************************************/

namespace Fazzinipierluigi\DatatablesEloquent;

use Carbon\Carbon;
use Carbon\CarbonTimeZone;

class DatatablesEloquent
{
    private $data_grid_raw_dataset;
    private $data_grid_filtered_dataset;
    private $filter_request;

    private $total_count = NULL;
    private $total_filtered = NULL;
    private $error = NULL;

    private $default_timezone;
    private $utc_timezone;

    public function __construct(string $tz = 'Europe/Rome')
    {
        $this->default_timezone = new CarbonTimeZone($tz);
        $this->utc_timezone = new CarbonTimeZone('UTC');
    }

    /**
     * @param string $tz The timezone valid rappresenation
     * @return void
     * */
    public function setTimezone(string $tz = NULL)
    {
        if (!empty($tz))
            $this->default_timezone = new CarbonTimeZone($tz);
        else
            $this->default_timezone = new CarbonTimeZone('Europe/Rome');
    }

    /**
     * @param \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder $data_set An instance of the query builder on which the filters will be applied
     * @param \Illuminate\Http\Request $request The instance of the "request" coming from the client
     * @param array|null $field_map The map from dt fields name provided in javascript and database column names, used for filters and if not provided the next parameter for order
     * @param array|null $order_map The map from dt fields name provided in javascript and database column names, used for sorting
     * @return void
     * */
    public function apply($data_set, $request, $field_map = NULL, $order_map = NULL)
    {
        $this->error = NULL;
        $this->total_filtered = NULL;
        $this->total_count = NULL;

        if(empty($data_set) && !in_array(get_class($data_set), ["Illuminate\Database\Query\Builder", "Illuminate\Database\Eloquent\Builder"]))
            $this->error = 'The "data_set" parameter must not be empty, and must be an instance of the classes: "Illuminate\Database\Query\Builder" or "Illuminate\Database\Eloquent\Builder"';

        if(empty($request) && get_class($request) != "Illuminate\Http\Request")
            $this->error = 'The parameter "request" must not be empty, and must be an instance of the class "Illuminate\Http\Request"';

        if(!is_null($field_map) && !is_array($field_map))
            $this->error = 'The parameter "field_map" must be null or an array';

        if($this->error != NULL)
            return FALSE; # Stop execution if where found a problem

        #dd($request->all());

        # Save provided query to local variables
        $this->data_grid_raw_dataset = clone $data_set;
        $this->data_grid_filtered_dataset = clone $data_set;
        # Get data from request to array format
        $this->filter_request = $request;
        $data_filters = $request->all();

        $this->total_count = $data_set->get()->count();

        if(!empty($data_filters['search']['value']))
        {

            $this->data_grid_filtered_dataset->where(function($query) use ($data_filters) {
                foreach($data_filters['columns'] as $column)
                {
                    if($column['searchable'] == 'true')
                        $query->orWhere($column['name'], 'like', '%'.$column['search']['value'].'%');
                }
            });

        }

        if(!empty($data_filters['columns'])) //
        {
            $filters = array_filter($data_filters['columns'], function($v) {
                if(isset($v['columnControl']))
                    return  !empty($v['columnControl']['search']['value'])
                            || $v['columnControl']['search']['logic'] == 'empty'
                            || $v['columnControl']['search']['logic'] == 'notEmpty'
                            || !empty($v['columnControl']['list']);
                else
                    return FALSE;
            });
            if(!empty($filters))
            {
                $this->data_grid_filtered_dataset = $this->processFilters($filters, $this->data_grid_filtered_dataset, $field_map);
            }
        }

        # Retrieve total count
        $this->total_filtered = $this->data_grid_filtered_dataset->get()->count();

        if(!empty($data_filters['order']))
        {
            foreach($data_filters['order'] as $sort)
            {
                $sort_field = (empty($order_map[$sort['name']]))?$sort['name']:$order_map[$sort['name']];
                $this->data_grid_filtered_dataset->orderBy($sort_field, $sort['dir']);
            }
        }

        if(!empty($data_filters['start']) || !empty($data_filters['length']))
        {
            $this->data_grid_filtered_dataset->skip(($data_filters['start'] ?? 0))->take(($data_filters['length'] ?? 8446744073709551616));
        }

        return TRUE;
    }

    /**
     * @return mixed
     */
    public function getData()
    {
        return $this->data_grid_filtered_dataset;
    }

    /**
     * @param $output
     * @return array
     * @throws \Exception
     */
    public function getArray($output = NULL)
    {
        $response = [];

        if(isset($this->filter_request->draw))
        {
            $response["draw"] = intval($this->filter_request->draw);
        }

        if(!is_null($this->total_count))
        {
            $response["recordsTotal"] = $this->total_count;
        }

        if(!is_null($this->total_filtered))
        {
            $response["recordsFiltered"] = $this->total_filtered;
        }

        if(!is_null($this->error))
        {
            $response["error"] = $this->error;
            return $response;
        }

        if($output !== NULL && strtolower(get_class($output)) === "closure")
        {
            $response["data"] = [];
            foreach($this->data_grid_filtered_dataset->get() as $data_row)
            {
                $tmp_data = $output($data_row);
                if(!is_array($tmp_data))
                {
                    $response['error'] = 'The function you provided must return an associative array';
                    break;
                }

                if(!empty($tmp_data))
                    if(!$this->is_multi_array($tmp_data))
                        $response["data"][] = $tmp_data;
                    else
                        $response["data"] = array_merge($response["data"], $tmp_data);
            }
        }
        else
        {
            $response["data"] = $this->data_grid_filtered_dataset->get()->toArray();
        }

        return $response;
    }

    /**
     * @param $output
     * @return \Illuminate\Http\JsonResponse
     * @throws \Exception
     */
    public function getResponse($output = NULL)
    {
        $response_array = $this->getArray($output);
        return response()->json($response_array);
    }

    /**
     * @param $expression
     * @param $query
     * @param $fields_map
     * @return mixed
     */
    private function processFilters($expression, $query, $fields_map)
    {
        foreach($expression as $column)
        {
            $field = (empty($fields_map[$column['data']]))?$column['data']:$fields_map[$column['data']];
            switch($column['columnControl']['search']['type'])
            {
                case 'text':
                    switch($column['columnControl']['search']['logic'])
                    {
                        case 'contains':
                            $this->setFilter($query, 'where', $field, 'LIKE', '%'.$column['columnControl']['search']['value'].'%');
                            break;

                        case 'notContains':
                            $this->setFilter($query, 'where', $field, 'NOT LIKE', '%'.$column['columnControl']['search']['value'].'%');
                            break;

                        case 'equal':
                            $this->setFilter($query, 'where', $field, '=', $column['columnControl']['search']['value']);
                            break;

                        case 'notEqual':
                            $this->setFilter($query, 'where', $field, '<', $column['columnControl']['search']['value']);
                            break;

                        case 'starts':
                            $this->setFilter($query, 'where', $field, 'LIKE', $column['columnControl']['search']['value'].'%');
                            break;

                        case 'ends':
                            $this->setFilter($query, 'where', $field, 'LIKE', '%'.$column['columnControl']['search']['value']);
                            break;

                        case 'empty':
                            $this->setFilter($query, 'where', $field, 'empty', $column['columnControl']['search']['value']);
                            break;

                        case 'notEmpty':
                            $this->setFilter($query, 'where', $field, 'notEmpty', $column['columnControl']['search']['value']);
                            break;
                    }
                    break;

                case 'num':
                    switch($column['columnControl']['search']['logic'])
                    {
                        case 'equal':
                            $this->setFilter($query, 'where', $field, '=', $column['columnControl']['search']['value']);
                            break;

                        case 'notEqual':
                            $this->setFilter($query, 'where', $field, '<>', $column['columnControl']['search']['value']);
                            break;

                        case 'greater':
                            $this->setFilter($query, 'where', $field, '>', $column['columnControl']['search']['value']);
                            break;

                        case 'greaterOrEqual':
                            $this->setFilter($query, 'where', $field, '>=', $column['columnControl']['search']['value']);
                            break;

                        case 'less':
                            $this->setFilter($query, 'where', $field, '<', $column['columnControl']['search']['value']);
                            break;

                        case 'lessOrEqual':
                            $this->setFilter($query, 'where', $field, '<=', $column['columnControl']['search']['value']);
                            break;

                        case 'empty':
                            $this->setFilter($query, 'where', $field, 'empty', $column['columnControl']['search']['value']);
                            break;

                        case 'notEmpty':
                            $this->setFilter($query, 'where', $field, 'notEmpty', $column['columnControl']['search']['value']);
                            break;
                    }
                    break;

                case 'date':
                    if($column['columnControl']['search']['mask'])
                        $date_format_mask = $column['columnControl']['search']['mask'];
                    elseif(preg_match('/^\d{4}-[01]\d-[0-3]\dT[0-2]\d:[0-5]\d:[0-5]\d(?:\.\d+)?Z?$/', $column['columnControl']['search']['value']))
                        $date_format_mask = 'Y-m-d\TH:i:s';
                    elseif(preg_match('/^(([12]\d{3})-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01]))$/', $column['columnControl']['search']['value']))
                        $date_format_mask = 'Y-m-d';
                    else
                    {
                        $this->error = 'date format not recognized';
                        return FALSE;
                    }
                    $searchDate = Carbon::createFromFormat($date_format_mask, $column['columnControl']['search']['value'], $this->default_timezone)->setTimezone($this->utc_timezone);

                    switch($column['columnControl']['search']['logic'])
                    {
                        case 'equal':
                            $this->setFilter($query, 'where', $field, '=', $column['columnControl']['search']['value']);
                            break;

                        case 'notEqual':
                            $this->setFilter($query, 'where', $field, '<>', $column['columnControl']['search']['value']);
                            break;

                        case 'greater':
                            $this->setFilter($query, 'where', $field, '>', $column['columnControl']['search']['value']);
                            break;

                        case 'less':
                            $this->setFilter($query, 'where', $field, '<', $column['columnControl']['search']['value']);
                            break;

                        case 'empty':
                            $this->setFilter($query, 'where', $field, 'empty', $column['columnControl']['search']['value']);
                            break;

                        case 'notEmpty':
                            $this->setFilter($query, 'where', $field, 'notEmpty', $column['columnControl']['search']['value']);
                            break;
                    }
                    break;
            }
        }

        return $query;
    }

    private function setFilter(&$query, $clause, $field, $operator, $value)
    {
        if(is_string($field))
        {
            if($operator == 'empty')
            {
                if(is_string($value))
                {
                    $query->where(function($q) use ($field) {
                        $q->whereNull($field)
                          ->orWhere($field, '=', '');
                    });
                }
                else
                {
                    $query->whereNull($field, $operator, $value);
                }
            }
            elseif($operator == 'notEmpty')
            {
                if(is_string($value))
                {
                    $query->where(function($q) use ($field) {
                        $q->whereNotNull($field)
                          ->where($field, '<>', '');
                    });
                }
                else
                {
                    $query->whereNotNull($field, $operator, $value);
                }
            }
            else
            {
                $query->{$clause}($field, $operator, $value);
            }
        }
        elseif(is_array($field))
        {
            $query->{$clause}(function($filter_clause) use ($clause, $field, $operator, $value) {
                if($operator == 'empty')
                {
                    if(is_string($value))
                    {
                        $filter_clause->where(function($q) use ($field) {
                            $q->whereNull($field)
                              ->orWhere($field, '=', '');
                        });
                    }
                    else
                    {
                        foreach($field as $curr_field)
                            $filter_clause->whereNull($curr_field, $operator, $value);
                    }
                }
                elseif($operator == 'notEmpty')
                {
                    if(is_string($value))
                    {
                        $filter_clause->where(function($q) use ($field) {
                            $q->whereNotNull($field)
                              ->where($field, '<>', '');
                        });
                    }
                    else
                    {
                        foreach($field as $curr_field)
                            $filter_clause->whereNotNull($curr_field, $operator, $value);
                    }
                }
                else
                {
                    $tmp_map = $field;
                    $tmp_field = array_shift($tmp_map);

                    $filter_clause->where($tmp_field, $operator, $value);

                    foreach($tmp_map as $curr_field)
                        $filter_clause->orWhere($curr_field, $operator, $value);
                }
            });
        }
    }

    private function is_multi_array($a)
    {
        $rv = array_filter($a,'is_array');
        $array_count = count($rv);
        return ($array_count > 0 && count($a) == $array_count);
    }
}
